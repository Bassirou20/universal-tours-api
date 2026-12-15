<?php

namespace App\Http\Controllers\API;

use App\Exports\FacturesExport;
use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\DemandeVisa;
use App\Models\Facture;
use App\Models\Reservation;
use App\Models\User;
use App\Observers\PaiementObserver;
use App\Services\Echeancier;
use App\Services\FacturationService;
use App\Services\FactureDossier;
use App\Services\TriReservations;
use App\Support\FactureFilters;
use App\Support\ReservationFilters;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

class FactureController extends Controller
{
    private const DOSSIER = ['reservation.client', 'demandeVisa.client', 'inscription.client', 'inscription.depart.voyage', 'dossier.client', 'groupe:id,numero', 'echeances', 'paiements'];
    private const DETAIL = ['reservation.client', 'reservation.produit', 'reservation.forfait', 'reservation.participants', 'reservation.passenger',
        'reservation.flightDetails', 'reservation.hotelDetails', 'reservation.carDetails', 'reservation.assuranceDetails', 'reservation.evisaDetails', 'demandeVisa.client', 'demandeVisa.demandeurs',
        'inscription.client', 'inscription.depart.voyage', 'inscription.lignes', 'inscription.voyageurs', 'dossier.client', 'groupe:id,numero', 'echeances', 'paiements'];

    /**
     * GET /factures?search=&etat=a_regler|impayee|partielle|a_relancer|payee|annulee&client_id=&reservation_id=&date_from=&date_to=&tri=recent|reste|ancien
     * Compteurs et totaux portent sur toute la recherche, pas sur la page affichée.
     */
    public function index(Request $request)
    {
        $base = FactureFilters::base($request);
        $etat = FactureFilters::etatDemande($request);
        $q = FactureFilters::etat((clone $base)->select('factures.*')->selectRaw(FactureFilters::SQL_PAYE . ' as paye_calc'), $etat);
        $page = FactureFilters::trier($q->with([...self::DOSSIER, Facture::AVEC_CREATEUR]), $request->get('tri'))->paginate(min(200, max(1, (int) $request->get('per_page', 10))));
        $page->getCollection()->transform(fn (Facture $f) => $this->ligne($f));

        $totaux = FactureFilters::etat((clone $base), $etat)->whereNotIn('factures.statut', FactureFilters::INACTIVES)
            ->selectRaw('coalesce(sum(montant_total), 0) as total, coalesce(sum(' . FactureFilters::SQL_PAYE . '), 0) as paye, coalesce(sum(' . FactureFilters::SQL_RESTE . '), 0) as reste')->toBase()->first();

        return response()->json(array_merge($page->toArray(), [
            'counts' => collect(FactureFilters::ETATS)->mapWithKeys(fn ($e) => [$e => FactureFilters::etat(clone $base, $e)->count()]),
            'tous'   => (clone $base)->count(),
            'totaux' => ['total' => round((float) $totaux->total, 2), 'paye' => round((float) $totaux->paye, 2), 'reste' => round((float) $totaux->reste, 2)],
        ]));
    }

    /** GET /factures/non-facturees : réservations confirmées sans facture. */
    public function nonFacturees(Request $request)
    {
        $q = Reservation::query()->with('client:id,nom,prenom,telephone,deleted_at');
        ReservationFilters::sansFacture($q);
        ReservationFilters::search($q, (string) $request->get('search'));
        $total = (float) (clone $q)->sum('montant_total');
        $page = $q->orderByDesc('created_at')->paginate(min(100, max(1, (int) $request->get('per_page', 20))), ['id', 'reference', 'type', 'client_id', 'montant_total', 'created_at']);

        return response()->json(array_merge($page->toArray(), ['montant' => round($total, 2)]));
    }

    /**
     * GET /factures/a-trier : les ventes sans facture (réservations confirmées, visas importés),
     * groupées par client, avec ce que le fichier d'origine disait du paiement.
     */
    public function aTrier(Request $request)
    {
        $q = Reservation::query()->with(['client:id,nom,prenom,telephone,deleted_at', 'participants:id,reservation_id,nom,prenom', 'flightDetails', 'assuranceDetails', 'hotelDetails']);
        ReservationFilters::sansFacture($q);
        ReservationFilters::search($q, (string) $request->get('search'));
        $resas = $q->orderBy('created_at')->orderBy('id')->limit(500)->get()->map(function (Reservation $r) {
            $p = $r->participants->first();
            $fd = $r->flightDetails;

            return ['kind' => 'reservation', 'id' => $r->id, 'client' => $r->client, 'client_id' => $r->client_id, 'reference' => $r->reference, 'date' => $r->created_at?->toDateString(),
                'montant' => (float) $r->montant_total, 'type' => $r->type_label, 'voyageur' => $p ? trim("{$p->prenom} {$p->nom}") : null, 'indication' => $r->import_paiement,
                'detail' => $fd ? implode(' - ', array_unique(array_filter([$fd->ville_depart, $fd->ville_arrivee]))) : ($r->hotelDetails?->etablissement ?? $r->assuranceDetails?->libelle)];
        });
        $visas = self::visasSansFacture((string) $request->get('search'))->map(function (DemandeVisa $v) {
            $d = $v->demandeurs->first();

            return ['kind' => 'visa', 'id' => $v->id, 'client' => $v->client, 'client_id' => $v->client_id, 'reference' => $v->reference, 'date' => $v->created_at?->toDateString(),
                'montant' => (float) $v->montant_total, 'type' => 'Visa', 'voyageur' => $d ? trim("{$d->prenom} {$d->nom}") : null,
                'indication' => preg_match('/Paiement noté : (.+)$/u', (string) $v->notes, $m) ? $m[1] : null, 'detail' => $v->pays_destination];
        });
        $rows = $resas->concat($visas)->sortBy(fn ($l) => $l['date'] . sprintf('%010d', $l['id']))->values();
        $groupes = $rows->groupBy('client_id')->map(fn ($g) => [
            'client' => ['id' => $g[0]['client_id'], 'nom' => trim(($g[0]['client']?->prenom ?? '') . ' ' . ($g[0]['client']?->nom ?? '')) ?: 'Sans client'],
            'montant' => round((float) $g->sum('montant'), 2),
            'lignes' => $g->map(fn ($l) => collect($l)->except(['client', 'client_id'])->all())->values(),
        ])->sortByDesc('montant')->values();

        return response()->json(['groupes' => $groupes, 'total' => $rows->count(), 'visas' => $visas->count(), 'montant' => round((float) $rows->sum('montant'), 2)]);
    }

    /** Demandes de visa sans facture active (visas importés), hors annulées. */
    private static function visasSansFacture(string $search)
    {
        $q = DemandeVisa::query()->with(['client:id,nom,prenom,telephone,deleted_at', 'demandeurs:id,demande_visa_id,nom,prenom'])
            ->where('statut', '!=', DemandeVisa::STATUT_ANNULE)->where('montant_total', '>', 0)
            ->whereDoesntHave('factures', fn ($f) => $f->where('statut', '!=', 'annule'));
        foreach (preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) as $mot) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $mot) . '%';
            $q->where(fn ($w) => $w->where('reference', 'like', $like)->orWhere('pays_destination', 'like', $like)
                ->orWhereHas('client', fn ($c) => $c->where('nom', 'like', $like)->orWhere('prenom', 'like', $like)->orWhere('telephone', 'like', $like))
                ->orWhereHas('demandeurs', fn ($d) => $d->where('nom', 'like', $like)->orWhere('prenom', 'like', $like)));
        }

        return $q->orderBy('created_at')->orderBy('id')->limit(500)->get();
    }

    /** POST /factures/trier : dit lesquelles sont payées, dues ou payées en partie (responsables). */
    public function trier(Request $request)
    {
        $data = $request->validate([
            'mode_paiement'    => ['required', 'in:especes,carte,virement,wave,orange_money,free_money,cheque'],
            'lignes'           => ['required', 'array', 'min:1', 'max:500'],
            'lignes.*.id'      => ['required', 'integer'],
            'lignes.*.kind'    => ['sometimes', 'in:reservation,visa'],
            'lignes.*.etat'    => ['required', 'in:payee,due,partielle'],
            'lignes.*.montant' => ['nullable', 'numeric', 'min:0'],
        ]);
        // Chaque vente une seule fois, et seulement celles de l'agence
        $lignes = collect($data['lignes'])->map(fn ($l) => $l + ['kind' => 'reservation'])->unique(fn ($l) => $l['kind'] . '-' . $l['id'])->values();
        foreach ($lignes as $i => $l) {
            $existe = $l['kind'] === 'visa' ? DemandeVisa::whereKey($l['id'])->exists() : Reservation::whereKey($l['id'])->exists();
            if (! $existe) {
                throw \Illuminate\Validation\ValidationException::withMessages(["lignes.{$i}.id" => 'Cette vente est introuvable.']);
            }
        }

        return response()->json(TriReservations::trier($lignes->all(), $data['mode_paiement'], $request->user()?->id));
    }

    public function defaireTri(Request $request)
    {
        $data = $request->validate(['factures' => ['required', 'array', 'min:1', 'max:500'], 'factures.*' => ['integer']]);

        return response()->json(['defaites' => TriReservations::defaire($data['factures'], $request->user()?->id)]);
    }

    public function export(Request $request)
    {
        return Excel::download(new FacturesExport($request), 'factures.xlsx');
    }

    public function show($id)
    {
        $f = Facture::with(self::DETAIL)->with(['paiements.user:id,nom,prenom', Facture::AVEC_CREATEUR])->findOrFail($id);

        return response()->json($this->detail($f));
    }

    /** La fiche complète : lignes et paiements d'une facture de dossier, échéances avec leur état. */
    private function detail(Facture $f): array
    {
        $ligne = $this->ligne($f);
        $plus = ['pay_meta' => $this->payMeta($f), 'echeances' => Echeancier::etats($f, (float) $ligne['paye'])];
        if ($f->estGroupe()) {
            $plus['lignes'] = FactureDossier::lignes($f)->values();
            $plus['paiements'] = FactureDossier::paiementsVus($f)->map(fn ($p) => $p->toArray())->values();
        }

        return array_merge($ligne, $plus);
    }

    /** PATCH /factures/{facture} : l'échéance. */
    public function update(Request $request, Facture $facture)
    {
        $data = $request->validate(['due_date' => ['nullable', 'date']]);
        if ($facture->echeances()->exists()) {
            return response()->json(['message' => 'Cette facture se paie en plusieurs fois : changez plutôt la date de ses échéances.'], 422);
        }
        $facture->update($data);

        return response()->json($this->ligne($facture->fresh(self::DETAIL)));
    }

    /** PUT /factures/{facture}/echeances {echeances: [{date, montant, libelle}]} : une liste vide supprime le plan. */
    public function echeances(Request $request, Facture $facture)
    {
        $data = $request->validate([
            'echeances'           => ['present', 'array', 'max:' . Echeancier::MAX],
            'echeances.*.date'    => ['required', 'date'],
            'echeances.*.montant' => ['required', 'numeric', 'min:1', 'max:999999999'],
            'echeances.*.libelle' => ['nullable', 'string', 'max:100'],
        ], [
            'echeances.*.date.required'    => 'Chaque échéance a une date.',
            'echeances.*.montant.required' => 'Chaque échéance a un montant.',
            'echeances.*.montant.min'      => 'Chaque échéance a un montant.',
        ]);
        Echeancier::definir($facture, $data['echeances']);

        return response()->json($this->detail(Facture::with(self::DETAIL)->with(['paiements.user:id,nom,prenom', Facture::AVEC_CREATEUR])->findOrFail($facture->id)));
    }

    /** POST /factures {reservation_id} : facture une réservation qui ne l'est pas encore. */
    public function storeStandalone(Request $request)
    {
        $data = $request->validate(['reservation_id' => ['required', 'integer', existsInTenant('reservations')]], [
            'reservation_id.required' => 'Choisissez la réservation à facturer.',
        ]);

        return $this->store($request, Reservation::findOrFail($data['reservation_id']));
    }

    public function store(Request $request, Reservation $reservation)
    {
        if ((float) $reservation->montant_total <= 0) {
            return response()->json(['message' => "Cette réservation n'a pas de prix : complétez-la avant de la facturer.", 'errors' => ['montant_total' => ['Montant total doit être > 0.']]], 422);
        }
        $existe = FacturationService::principale($reservation) !== null;
        $f = FacturationService::garantir($reservation, $reservation->statut === Reservation::STATUT_CONFIRME);

        return response()->json($this->ligne($f->load(self::DOSSIER)), $existe ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    public function emettre(Facture $facture)
    {
        if ($facture->statut === 'annule') {
            return response()->json(['message' => "Impossible d'émettre une facture annulée."], 422);
        }
        if ($facture->statut === 'brouillon') {
            $facture->update(['statut' => 'emis']);
            PaiementObserver::syncStatut($facture);
        }

        return response()->json(['message' => 'Facture émise.', 'facture' => $facture->fresh()->load(['reservation.client', 'paiements'])]);
    }

    /** POST /factures/{facture}/annuler {motif} : réservé aux responsables, jamais avec de l'argent dessus. */
    public function annulerFacture(Request $request, Facture $facture)
    {
        $this->responsable($request, 'annuler une facture');
        $data = $request->validate(['motif' => ['nullable', 'string', 'max:500']]);
        // Facture d'un dossier : elle est défaite, chaque achat retrouve sa facture et ses paiements
        if ($facture->estGroupe()) {
            FactureDossier::degrouper($facture, $data['motif'] ?? null, $request->user()?->id);

            return response()->json(['message' => 'Facture du dossier annulée : chaque achat retrouve sa facture.', 'facture' => $this->ligne($facture->fresh(self::DOSSIER))]);
        }
        if ($facture->inscription_id) {
            return response()->json(['message' => "Cette facture suit une inscription à un voyage : annulez l'inscription."], 422);
        }
        $net = (float) $facture->paiements()->where('statut', 'recu')->sum('montant');
        if (abs($net) > 0.5) {
            return response()->json(['message' => 'Cette facture a ' . number_format($net, 0, ',', ' ') . " XOF de paiements : annulez d'abord les paiements, ou annulez le dossier pour rendre l'argent au client."], 422);
        }
        if ($facture->statut !== 'annule') {
            $facture->update(['statut' => 'annule', 'motif_annulation' => $data['motif'] ?? null, 'annulee_le' => now(), 'annulee_par' => $request->user()?->id]);
        }

        return response()->json(['message' => 'Facture annulée.', 'facture' => $this->ligne($facture->fresh(self::DOSSIER))]);
    }

    /** Une facture émise ne s'efface pas (son numéro serait perdu) : elle s'annule. Seul un brouillon s'efface. */
    public function destroy(Request $request, Facture $facture)
    {
        $this->responsable($request, 'supprimer une facture');
        if ($facture->inscription_id) {
            return response()->json(['message' => "Cette facture suit une inscription à un voyage : elle ne se supprime pas. Annulez l'inscription."], 422);
        }
        if ($facture->statut !== 'brouillon' || $facture->paiements()->exists()) {
            return response()->json(['message' => 'Une facture émise ne se supprime pas : annulez-la, son numéro restera dans votre suite.'], 422);
        }
        $facture->delete();

        return response()->json(['message' => 'Brouillon supprimé.']);
    }

    public function pdf($id)
    {
        $f = Facture::findOrFail($id);
        if ($f->statut === 'annule') {
            return response()->json(['message' => "Impossible de générer le PDF d'une facture annulée."], 422);
        }

        return $this->pdfClient($f);
    }

    /** Ancien chemin : le PDF n'est plus déposé dans un dossier public. */
    public function pdfStream(Facture $facture)
    {
        return $this->pdf($facture->id);
    }

    /** Le seul PDF de facture : ni prix d'achat, ni frais, ni passeport, ni note interne. */
    public function pdfClient(Facture $facture)
    {
        $facture->load(self::DETAIL);
        $agency = Agency::find($facture->agency_id);
        $pay = $this->payMeta($facture);

        return Pdf::loadView('pdf.facture', [
            'facture' => $facture, 'pay' => $pay, 'logoPath' => $agency?->logoFilePath(), 'agency' => $agency,
            'lignesDossier' => $facture->estGroupe() ? FactureDossier::lignes($facture)->reject(fn ($l) => $l['annulee'])->values() : null,
            'echeances' => Echeancier::etats($facture, (float) $pay['paid']),
        ])->setPaper('a4')->stream("facture-{$facture->numero}.pdf", ['Attachment' => false]);
    }

    private function responsable(Request $request, string $action): void
    {
        abort_unless(in_array($request->user()?->role, [User::ROLE_OWNER, User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN], true), 403, "Seul un responsable peut {$action}.");
    }

    /** La facture avec son état réel, son client et son dossier. */
    private function ligne(Facture $f): array
    {
        $paye = $f->paye_calc !== null ? (float) $f->paye_calc : FactureDossier::paye($f);
        [$client, $url, $objet] = PaiementObserver::contexte($f);
        $c = $f->clientPayeur();
        $groupe = $f->estGroupe();

        return array_merge($f->toArray(), [
            'paye' => round($paye, 2), 'reste' => in_array($f->statut, FactureFilters::INACTIVES, true) ? 0.0 : round(max(0, (float) $f->montant_total - $paye), 2),
            'etat' => FactureFilters::etatDe($f, $paye),
            'client' => $c ? ['id' => $c->id, 'nom' => $client, 'prenom' => $c->prenom, 'telephone' => $c->telephone] : null,
            'dossier' => ['url' => $url, 'libelle' => $objet, 'kind' => $groupe ? 'dossier' : ($f->inscription_id ? 'voyage' : ($f->demande_visa_id ? 'visa' : ($f->reservation_id ? 'reservation' : null))),
                'type' => $groupe ? 'Dossier' : ($f->reservation?->type_label ?? ($f->demande_visa_id ? 'Visa' : ($f->inscription_id ? 'Voyage' : null))),
                'annule' => in_array($f->reservation?->statut ?? $f->demandeVisa?->statut ?? $f->inscription?->statut, ['annulee', 'annule'], true)],
            // Achat regroupé : la facture que le client a reçue
            'groupe' => $f->groupe_id ? ['id' => $f->groupe_id, 'numero' => $f->groupe?->numero] : null,
            'echeancier' => Echeancier::resume($f, $paye),
        ]);
    }

    private function payMeta(Facture $f): array
    {
        $total = (float) ($f->montant_total ?? 0);
        $paid = max(0, FactureDossier::paye($f));
        $remaining = max(0, $total - $paid);

        return [
            'total' => $total, 'paid' => $paid, 'remaining' => $remaining, 'percent' => $total > 0 ? (int) min(100, floor($paid / $total * 100)) : 0,
            'label' => $paid <= 0.5 ? 'NON PAYÉ' : ($remaining > 0.5 ? 'PARTIELLEMENT PAYÉ' : 'PAYÉ'),
        ];
    }
}
