<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\ClotureMois;
use App\Models\DemandeVisa;
use App\Models\Participant;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Clotures;
use App\Services\CompteResultat;
use App\Services\CoutVente;
use App\Services\EncaissementService;
use App\Services\PrixAchat;
use App\Support\CompteResultatExcel;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Travail du comptable et des responsables : prix d'achat, clôture des mois, compte de résultat. */
class ComptabiliteController extends Controller
{
    private const MOIS = '/^\d{4}-(0[1-9]|1[0-2])$/';

    // ── Prix d'achat ─────────────────────────────────────────────────────────

    /** GET /rapports/prix-achat : ventes dont le prix d'achat n'est pas connu, les plus récentes d'abord. */
    public function ventesSansPrixAchat(Request $request)
    {
        $d = $request->validate(['mois' => ['nullable', 'regex:' . self::MOIS], 'annee' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'search' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $clos = Clotures::moisClos((int) current_agency()?->id);
        $filtrer = function ($q, string $t) use ($d) {
            CoutVente::sansDepenseReliee($q, $t, $t === 'reservations' ? 'reservation_id' : 'demande_visa_id')->where("{$t}.montant_total", '>', 0);
            if (! empty($d['mois'])) {
                $q->whereBetween("{$t}.created_at", [Carbon::parse($d['mois'] . '-01')->startOfDay(), Carbon::parse($d['mois'] . '-01')->endOfMonth()]);
            } elseif (! empty($d['annee'])) {
                $q->whereBetween("{$t}.created_at", [Carbon::create((int) $d['annee'], 1, 1)->startOfDay(), Carbon::create((int) $d['annee'], 12, 31)->endOfDay()]);
            }
            foreach (preg_split('/\s+/', trim((string) ($d['search'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $mot) {
                $q->where(fn ($w) => $w->where("{$t}.reference", 'like', "%{$mot}%")
                    ->orWhereHas('client', fn ($c) => $c->withTrashed()->where(fn ($n) => $n->where('nom', 'like', "%{$mot}%")->orWhere('prenom', 'like', "%{$mot}%"))));
            }

            return $q->selectRaw("{$t}.id, {$t}.created_at")->toBase()->get();
        };
        $toutes = $filtrer(Reservation::query()->where('reservations.statut', Reservation::STATUT_CONFIRME)->whereRaw(PrixAchat::SQL_INCONNU), 'reservations')->map(fn ($r) => ['reservation', $r->id, $r->created_at])
            ->concat($filtrer(DemandeVisa::query()->where('demandes_visa.statut', '!=', DemandeVisa::STATUT_ANNULE)->whereRaw(PrixAchat::SQL_VISA_INCONNU), 'demandes_visa')->map(fn ($v) => ['visa', $v->id, $v->created_at]));
        [$fermees, $ouvertes] = $toutes->partition(fn ($l) => in_array(substr((string) $l[2], 0, 7), $clos, true));

        $parPage = (int) ($d['per_page'] ?? 20);
        $derniere = max(1, (int) ceil($ouvertes->count() / $parPage));
        $page = min((int) ($d['page'] ?? 1), $derniere);
        $lot = $ouvertes->sortByDesc(fn ($l) => $l[2] . sprintf('%010d', $l[1]))->values()->forPage($page, $parPage);
        $client = ['client' => fn ($q) => $q->withTrashed()];
        $resas = Reservation::query()->with($client + ['participants', 'flightDetails', 'hotelDetails', 'carDetails', 'assuranceDetails'])->findMany($lot->where(0, 'reservation')->pluck(1))->keyBy('id');
        $visas = DemandeVisa::query()->with($client + ['demandeurs'])->findMany($lot->where(0, 'visa')->pluck(1))->keyBy('id');

        return response()->json([
            'data' => $lot->map(fn ($l) => $l[0] === 'visa' ? self::ligneVisa($visas[$l[1]]) : self::ligneReservation($resas[$l[1]]))->values(),
            'current_page' => $page, 'last_page' => $derniere, 'per_page' => $parPage, 'total' => $ouvertes->count(),
            // Les ventes d'un mois clôturé ne se complètent plus : on dit seulement combien il en reste
            'mois_clos' => $fermees->count(),
        ]);
    }

    /** PATCH /reservations/{reservation}/prix-achat */
    public function prixAchatReservation(Request $request, Reservation $reservation)
    {
        $d = $request->validate([
            'prix_achat' => ['nullable', 'required_without:passagers', 'numeric', 'min:0', 'max:999999999'],
            'passagers' => ['nullable', 'array', 'max:200'],
            'passagers.*.id' => ['required', 'integer'],
            'passagers.*.prix_achat' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ], ['prix_achat.required_without' => "Indiquez le prix d'achat.", 'passagers.*.prix_achat.required' => "Indiquez le prix d'achat de chaque passager."]);

        return response()->json(self::ligneReservation(PrixAchat::reservation($reservation, $d)->load(['client', 'participants'])));
    }

    /** PATCH /demandes-visa/{demande}/prix-achat : prix pour un demandeur. */
    public function prixAchatVisa(Request $request, DemandeVisa $demande)
    {
        $d = $request->validate(['prix_achat' => ['required', 'numeric', 'min:0', 'max:999999999']], ['prix_achat.required' => "Indiquez le prix d'achat."]);

        return response()->json(self::ligneVisa(PrixAchat::visa($demande, (float) $d['prix_achat'])->load(['client', 'demandeurs'])));
    }

    private static function ligneReservation(Reservation $r): array
    {
        $vol = $r->flightDetails;
        $passagers = PrixAchat::passagers($r);

        return self::ligne('reservation', $r, (string) $r->type, match ($r->type) {
            Reservation::TYPE_BILLET_AVION => implode(' - ', array_filter([$vol?->ville_depart, $vol?->ville_arrivee])),
            Reservation::TYPE_HOTEL => (string) $r->hotelDetails?->etablissement,
            Reservation::TYPE_VOITURE => (string) $r->carDetails?->vehicule,
            Reservation::TYPE_ASSURANCE => (string) $r->assuranceDetails?->libelle,
            default => '',
        }, PrixAchat::inconnu($r) ? null : (float) $r->montant_sous_total, (float) $r->montant_taxes) + [
            'nombre' => 1,
            // Un tarif par passager : chacun son prix d'achat
            'passagers' => $passagers->map(fn (Participant $p) => ['id' => $p->id, 'nom' => trim("{$p->prenom} {$p->nom}"), 'prix_achat' => (float) $p->prix_achat,
                'prix' => round((float) $p->prix_achat + (float) $p->frais * (1 + (float) $r->tva_taux / 100), 2)])->values(),
        ];
    }

    private static function ligneVisa(DemandeVisa $v): array
    {
        $n = max(1, $v->demandeurs->count());

        return self::ligne('visa', $v, 'visa', (string) $v->pays_destination, PrixAchat::visaInconnu($v) ? null : (float) $v->frais_consulaires, (float) $v->frais_service * $n)
            + ['nombre' => $n, 'passagers' => []];
    }

    private static function ligne(string $kind, Reservation|DemandeVisa $m, string $type, string $libelle, ?float $achat, float $frais): array
    {
        return ['kind' => $kind, 'id' => $m->id, 'reference' => (string) $m->reference, 'date' => $m->created_at?->toDateString(), 'type' => $type, 'libelle' => $libelle,
            'client' => trim(($m->client?->prenom ?? '') . ' ' . ($m->client?->nom ?? '')), 'prix' => (float) $m->montant_total, 'prix_achat' => $achat, 'frais' => $frais, 'tva' => (float) $m->montant_tva, 'tva_taux' => (float) $m->tva_taux];
    }

    // ── Compte de résultat ───────────────────────────────────────────────────

    /** GET /rapports/compte-resultat?annee=2026 */
    public function compteResultat(Request $request)
    {
        $request->validate(['annee' => ['nullable', 'integer', 'min:2000', 'max:2100']], ['annee.*' => 'Année non valable.']);
        $ceMois = now()->format('Y-m');
        $annee = (int) ($request->input('annee') ?: now()->year);
        $premier = CompteResultat::premierMois() ?? $ceMois;
        $chiffres = array_filter(CompteResultat::parMois($annee), fn ($c, $m) => $m <= $ceMois, ARRAY_FILTER_USE_BOTH);
        $clotures = ClotureMois::query()->where('mois', 'like', "{$annee}-%")->with(['auteur:id,prenom,nom', 'auteurReouverture:id,prenom,nom'])->orderByDesc('id')->get()->groupBy('mois');
        $nom = fn (?User $u) => $u ? (trim("{$u->prenom} {$u->nom}") ?: null) : null;
        $total = CompteResultat::additionner($chiffres);

        return response()->json([
            'annee' => $annee,
            'annees' => range(now()->year, min(now()->year, (int) substr($premier, 0, 4))),
            'mois' => collect($chiffres)->map(function ($c, $m) use ($clotures, $ceMois, $premier, $nom) {
                $derniere = $clotures->get($m)?->first();
                $active = $derniere?->actif ? $derniere : null;

                return self::resume($c) + [
                    'mois' => $m, 'en_cours' => $m === $ceMois, 'avant_debut' => $m < $premier,
                    'cloture' => $active ? ['le' => $active->cloture_le?->toDateString(), 'par' => $nom($active->auteur), 'a_change' => Clotures::aChange($active, $c)] : null,
                    // Rouvert et pas encore clôturé à nouveau : par qui, pourquoi
                    'rouvert' => $derniere && ! $active ? ['le' => $derniere->rouvert_le?->toDateString(), 'par' => $nom($derniere->auteurReouverture), 'motif' => $derniere->motif_reouverture] : null,
                ];
            })->values(),
            'total' => self::resume($total),
            'lignes' => CompteResultat::lignes([...array_values($chiffres), $total]),
        ]);
    }

    private static function resume(array $c): array
    {
        return ['nombre' => $c['nombre'], 'ventes' => round($c['total_ventes'], 2), 'achats' => round($c['total_achats'], 2), 'marge' => round($c['marge'], 2),
            'charges' => round($c['total_charges'], 2), 'resultat' => round($c['resultat'], 2), 'sans_prix_achat' => $c['sans_prix_achat'],
            'montant_sans_prix' => round($c['montant_sans_prix'], 2), 'achats_sans_vente' => $c['achats_sans_vente']];
    }

    /** GET /rapports/compte-resultat/excel?annee=2026 ou ?mois=2026-08 */
    public function compteResultatExcel(Request $request)
    {
        $d = $this->document($request);
        ActivityLog::record('export', "Export : {$d['titre']}");
        $c = CompteResultatExcel::classeur(current_agency(), $d['titre'], $d['titres'], $d['colonnes'], $d['total'], $d['notes']);

        return response()->streamDownload(fn () => (new Xlsx($c))->save('php://output'), $d['nom'] . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** GET /rapports/compte-resultat/pdf?annee=2026 ou ?mois=2026-08 */
    public function compteResultatPdf(Request $request)
    {
        $d = $this->document($request);
        ActivityLog::record('export', "PDF : {$d['titre']}");
        $agency = current_agency();
        $colonnes = $d['total'] ? [...$d['colonnes'], CompteResultat::additionner($d['colonnes'])] : $d['colonnes'];

        return Pdf::setOption(['isFontSubsettingEnabled' => true])->loadView('pdf.compte_resultat', $d + [
            'agency' => $agency, 'logoPath' => $agency?->logoFilePath(), 'lignes' => CompteResultat::lignes($colonnes),
            'entetes' => $d['total'] ? [...$d['titres'], 'Total'] : $d['titres'],
        ])->setPaper('a4', count($colonnes) > 4 ? 'landscape' : 'portrait')->stream($d['nom'] . '.pdf');
    }

    /** Ce que montrent l'Excel et le PDF : un mois (avec le cumul depuis janvier) ou une année, mois par mois. */
    private function document(Request $request): array
    {
        $d = $request->validate(['annee' => ['nullable', 'integer', 'min:2000', 'max:2100'], 'mois' => ['nullable', 'regex:' . self::MOIS]],
            ['annee.*' => 'Année non valable.', 'mois.regex' => 'Mois au format AAAA-MM.']);
        $ceMois = now()->format('Y-m');
        $mois = $d['mois'] ?? null;
        $annee = $mois ? (int) substr($mois, 0, 4) : (int) ($d['annee'] ?? now()->year);
        $jusqua = min($mois ?? "{$annee}-12", $ceMois);
        if (($mois ?? "{$annee}-01") > $ceMois) {
            EncaissementService::refus('Cette période n\'a pas encore commencé : choisissez un mois passé ou en cours.');
        }
        $chiffres = array_filter(CompteResultat::parMois($annee), fn ($c, $m) => $m <= $jusqua, ARRAY_FILTER_USE_BOTH);
        $clos = Clotures::moisClos((int) current_agency()?->id);
        $periode = $mois ? [$mois => $chiffres[$mois]] : $chiffres;
        $cumul = CompteResultat::additionner($periode);
        // Avant la première vente ou dépense de l'agence, il n'y a rien à clôturer
        $debut = CompteResultat::premierMois();
        $comptes = array_filter(array_keys($periode), fn ($m) => $debut && $m >= $debut);
        $ouverts = array_values(array_diff($comptes, $clos));
        $jour = fn (string $m) => Carbon::parse("{$m}-01")->locale('fr');

        if ($mois) {
            $titre = 'Compte de résultat, ' . Clotures::nom($mois);
            $colonnes = [$chiffres[$mois]];
            $titres = [Str::ucfirst(Clotures::nom($mois))];
            if (count($chiffres) > 1) {
                $colonnes[] = CompteResultat::additionner($chiffres);
                $titres[] = "Depuis janvier {$annee}";
            }
        } else {
            $titre = "Compte de résultat, année {$annee}" . ($jusqua < "{$annee}-12" ? ' (jusqu\'à ' . $jour($jusqua)->translatedFormat('F') . ')' : '');
            $colonnes = array_values($chiffres);
            $titres = array_map(fn ($m) => Str::ucfirst($jour($m)->translatedFormat('M')), array_keys($chiffres));
        }
        $notes = array_values(array_filter([
            $ouverts ? ($mois ? "Ce mois n'est pas clôturé : ces chiffres peuvent encore changer." : (count($ouverts) === count($comptes) ? "Aucun mois n'est clôturé : ces chiffres peuvent encore changer."
                : 'Mois pas encore clôturés, dont les chiffres peuvent changer : ' . implode(', ', array_map(fn ($m) => $jour($m)->translatedFormat('F'), $ouverts)) . '.')) : null,
            $cumul['sans_prix_achat'] > 0 ? ($cumul['sans_prix_achat'] > 1 ? "{$cumul['sans_prix_achat']} ventes n'ont" : "1 vente n'a") . ' pas de prix d\'achat (' . EncaissementService::money($cumul['montant_sans_prix'])
                . ' de ventes) : leur coût est compté égal au prix de vente, donc sans bénéfice.' : null,
            $cumul['achats_sans_vente'] > 0 ? 'Achats sans vente reliée : ' . $cumul['achats_sans_vente'] . '. Si leur prix est déjà dans une vente, ils comptent deux fois : reliez-les à cette vente dans Dépenses.' : null,
            'Ventes au mois où elles sont enregistrées, dépenses à leur date, payées ou à régler. Ce document ne comprend que ce qui est enregistré dans Hironda.',
        ]));

        return ['titre' => $titre, 'titres' => $titres, 'colonnes' => $colonnes, 'total' => ! $mois && count($colonnes) > 1, 'notes' => $notes,
            'nom' => 'Compte de resultat - ' . ($mois ?? $annee)];
    }

    // ── Clôture ──────────────────────────────────────────────────────────────

    /** GET /clotures/{mois} : ce qu'il vaut mieux régler avant de clôturer. */
    public function avantCloture(string $mois)
    {
        $this->moisValable($mois);

        return response()->json(Clotures::aVerifier($mois) + ['mois' => $mois, 'ouverts_avant' => Clotures::ouvertsAvant($mois, Clotures::moisClos((int) current_agency()?->id))->values()]);
    }

    /** POST /clotures */
    public function cloturer(Request $request)
    {
        $d = $request->validate(['mois' => ['required', 'regex:' . self::MOIS], 'avec_precedents' => ['sometimes', 'boolean']], ['mois.*' => 'Choisissez le mois à clôturer.']);
        $faits = Clotures::cloturer((int) current_agency()?->id, $d['mois'], (bool) ($d['avec_precedents'] ?? false), $request->user()->id);

        return response()->json(['mois' => $faits->pluck('mois')], 201);
    }

    /** POST /clotures/{mois}/rouvrir : responsables seulement, avec un motif. */
    public function rouvrir(Request $request, string $mois)
    {
        $this->moisValable($mois);
        if ($request->user()->role === User::ROLE_COMPTABLE) {
            return response()->json(['message' => 'Seul un responsable de l\'agence peut rouvrir un mois clôturé. Demandez-le lui en disant ce qui doit être corrigé.'], 403);
        }
        $d = $request->validate(['motif' => ['required', 'string', 'min:3', 'max:500']], ['motif.*' => 'Dites pourquoi ce mois est rouvert.']);
        Clotures::rouvrir((int) current_agency()?->id, $mois, trim($d['motif']), $request->user()->id);

        return response()->json(['mois' => $mois]);
    }

    private function moisValable(string $mois): void
    {
        abort_unless(preg_match(self::MOIS, $mois), 404);
    }
}
