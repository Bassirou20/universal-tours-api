<?php

namespace App\Http\Controllers\API;

use App\Exports\PaiementsExport;
use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\User;
use App\Observers\PaiementObserver;
use App\Services\EncaissementService;
use App\Services\FactureDossier;
use App\Services\InscriptionService;
use App\Services\SuiviClient;
use App\Support\PaiementFilters;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

class PaiementController extends Controller
{
    /** GET /paiements : recherche par client, facture, dossier ou référence ; totaux sur toute la sélection. */
    public function index(Request $request)
    {
        $base = PaiementFilters::base($request);
        $q = PaiementFilters::etat(PaiementFilters::tetes(clone $base), $request->get('statut'))
            ->with(['facture.reservation.client', 'facture.demandeVisa.client', 'facture.inscription.client', 'facture.inscription.depart.voyage',
                'facture.groupe.dossier.client', 'user:id,nom,prenom', Paiement::AVEC_CREATEUR])
            ->orderByDesc('date_paiement')->orderByDesc('id');
        $request->filled('mode_paiement') && $q->where('mode_paiement', $request->get('mode_paiement'));
        $page = $q->paginate(min(200, max(1, (int) $request->get('per_page', 50))));
        // Paiements répartis : leur montant entier, en une requête
        $lots = $page->getCollection()->pluck('lot')->filter()->unique()->values();
        $sommes = $lots->isEmpty() ? collect() : Paiement::whereIn('lot', $lots)->selectRaw('lot, sum(montant) as total')->groupBy('lot')->pluck('total', 'lot');
        $page->getCollection()->transform(fn (Paiement $p) => $this->ligne($p, $p->lot ? (float) ($sommes[$p->lot] ?? $p->montant) : null));

        $recus = (clone $base)->where('paiements.statut', 'recu');
        // Même règle que le tableau de bord : une mise en avoir réduit l'encaissé, l'avoir compte quand il est utilisé
        $parMode = (clone $recus)->selectRaw('mode_paiement, sum(montant) as total, count(*) as n')->groupBy('mode_paiement')->toBase()->get()
            ->map(fn ($m) => ['mode' => $m->mode_paiement, 'total' => round((float) $m->total, 2), 'nombre' => (int) $m->n])->sortByDesc('total')->values();
        $selection = $request->filled('mode_paiement') ? $parMode->where('mode', $request->get('mode_paiement')) : $parMode;

        return response()->json(array_merge($page->toArray(), [
            'par_mode' => $parMode,
            'totaux'   => [
                'encaisse'   => round((float) $selection->sum('total'), 2),
                'avoir'      => round((float) ($parMode->firstWhere('mode', Paiement::MODE_AVOIR)['total'] ?? 0), 2),
                'en_attente' => round((float) (clone $base)->where('paiements.statut', 'en_attente')->sum('montant'), 2),
            ],
            'counts'   => collect(['recu', 'en_attente', 'annule', 'rendu'])->mapWithKeys(fn ($s) => [$s => PaiementFilters::etat(PaiementFilters::tetes(clone $base), $s)->count()]),
        ]));
    }

    public function export(Request $request)
    {
        return Excel::download(new PaiementsExport($request), 'paiements.xlsx');
    }

    /** GET /paiements/{paiement}/recu : reçu PDF à remettre au client. */
    public function recu(Paiement $paiement)
    {
        abort_unless($paiement->statut === 'recu', 422, "Il n'y a pas de reçu pour un paiement qui n'est pas reçu.");
        [$paiement, $f] = self::pourRecu($paiement);
        $agency = Agency::find($paiement->agency_id);
        [$client] = PaiementObserver::contexte($f);
        $paye = FactureDossier::paye($f);

        return Pdf::loadView('pdf.recu_paiement', [
            'paiement' => $paiement, 'facture' => $f, 'agency' => $agency, 'logoPath' => $agency?->logoFilePath(), 'client' => $client,
            'reference' => $f->reservation?->reference ?? $f->demandeVisa?->reference ?? $f->inscription?->reference ?? $f->dossier?->reference ?? $f->numero,
            'mode' => SuiviClient::mode((string) $paiement->mode_paiement),
            'reglement' => ['total' => (float) $f->montant_total, 'paye' => $paye, 'reste' => max(0, (float) $f->montant_total - $paye)],
        ])->setPaper('a5')->stream("recu-{$paiement->id}.pdf", ['Attachment' => false]);
    }

    /**
     * Le reçu porte sur ce que le client a payé et sur la facture qu'il a reçue : le paiement
     * entier s'il a été réparti, la facture du dossier si l'achat y est regroupé.
     *
     * @return array{0: Paiement, 1: Facture}
     */
    public static function pourRecu(Paiement $p): array
    {
        $f = $p->facture;
        $g = $f?->groupe_id ? Facture::find($f->groupe_id) : null;

        return [FactureDossier::avecMontantDuLot($p), $g && $g->statut !== 'annule' ? $g : $f];
    }

    public function store(Request $request, Facture $facture)
    {
        $data = $request->validate(self::regles(), self::messages());
        $p = EncaissementService::encaisser($facture, $data, $request->user()?->id);
        $f = $facture->fresh(['reservation.client', 'paiements']);
        $paid = FactureDossier::paye($f);

        return response()->json([
            'message' => 'Paiement enregistré', 'paiement' => $p, 'paid' => $paid,
            'remaining' => max(0, (float) $f->montant_total - $paid), 'facture' => $f,
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, Paiement $paiement)
    {
        $this->responsable($request);
        $data = $request->validate(array_merge(self::regles(), [
            'montant' => ['sometimes', 'numeric', 'min:1'], 'mode_paiement' => ['sometimes', Rule::in(Paiement::MODES)],
            'statut' => ['nullable', 'in:recu,en_attente,annule'], 'motif' => ['nullable', 'string', 'max:500'],
        ]), self::messages());
        $p = EncaissementService::modifier($paiement, $data, $request->user()?->id);

        return response()->json(['message' => 'Paiement mis à jour.', 'paiement' => $p, 'facture' => $p->facture->fresh()->load('paiements')]);
    }

    /** POST /paiements/{paiement}/annuler {motif} */
    public function annuler(Request $request, Paiement $paiement)
    {
        $this->responsable($request);
        $data = $request->validate(['motif' => ['required', 'string', 'max:500']], ['motif.required' => 'Indiquez pourquoi ce paiement est annulé.']);

        return response()->json(['message' => 'Paiement annulé.', 'paiement' => EncaissementService::annuler($paiement, trim($data['motif']), $request->user()?->id)]);
    }

    /** Un paiement ne s'efface plus : la suppression l'annule, il reste visible. */
    public function destroy(Request $request, Paiement $paiement)
    {
        $this->responsable($request);
        EncaissementService::annuler($paiement, $request->get('motif'), $request->user()?->id);

        return response()->json(['message' => 'Paiement annulé.']);
    }

    public static function regles(): array
    {
        return [
            'montant'       => ['required', 'numeric', 'min:1'],
            'mode_paiement' => ['required', Rule::in(Paiement::MODES)],
            'reference'     => ['nullable', 'string', 'max:100'],
            'statut'        => ['nullable', 'in:recu,en_attente'],
            'date_paiement' => ['nullable', 'date', 'before_or_equal:' . now()->addDay()->toDateString()],
            'notes'         => ['nullable', 'string', 'max:1000'],
        ];
    }

    public static function messages(): array
    {
        return ['montant.required' => 'Indiquez le montant.', 'montant.min' => 'Le montant doit être supérieur à zéro.',
            'date_paiement.before_or_equal' => 'La date du paiement est dans le futur.', 'mode_paiement.required' => 'Choisissez le mode de paiement.'];
    }

    private function responsable(Request $request): void
    {
        abort_unless(in_array($request->user()?->role, [User::ROLE_OWNER, User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN], true), 403,
            'Seul un responsable peut modifier ou annuler un paiement.');
    }

    private function ligne(Paiement $p, ?float $montantLot = null): array
    {
        // Achat regroupé : le paiement se présente sur la facture du dossier
        $g = $p->facture?->groupe;
        $f = $g && $g->statut !== 'annule' ? $g : $p->facture;
        [$client, $url, $objet] = $f ? PaiementObserver::contexte($f) : [null, null, null];
        $c = $f?->clientPayeur();

        return array_merge($p->toArray(), [
            'client' => $client, 'dossier' => ['url' => $url, 'libelle' => $objet], 'rendu' => (float) $p->montant < 0,
            'par' => $p->user ? trim("{$p->user->prenom} {$p->user->nom}") : null,
            'telephone' => $c?->telephone,
        ], $f && $f !== $p->facture ? ['facture_id' => $f->id, 'facture' => ['id' => $f->id, 'numero' => $f->numero]] : [],
            $montantLot !== null ? ['montant' => round($montantLot, 2)] : []);
    }
}
