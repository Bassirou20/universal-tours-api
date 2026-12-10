<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\DemandeVisa;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\Inscription;
use App\Models\Reservation;
use App\Models\User;
use App\Models\VoyageDepart;
use App\Support\FactureFilters;
use App\Support\ReservationFilters;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Tableau de bord : peu de chiffres, mais justes, et ce qu'il faut faire.
 *
 *  - kpis      : encaissé ce mois (et mois précédent), reste à encaisser,
 *                réservations du mois, visas en cours ;
 *  - a_faire   : prochains départs (7 jours), factures à relancer, visas à déposer ;
 *  - series    : encaissements des 12 derniers mois.
 *
 * Le chiffre d'affaires se lit sur les PAIEMENTS reçus (date_paiement) : le
 * statut des factures n'est pas une source fiable (« emis », « paye_partiellement »,
 * « paye_totalement » coexistent selon le parcours d'encaissement).
 */
class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $today = Carbon::today();
        $monthStart = $today->copy()->startOfMonth();
        $prevStart = $monthStart->copy()->subMonthNoOverflow();
        $prevSamePoint = $prevStart->copy()->addDays($today->day - 1)->min($monthStart->copy()->subDay());

        // ── Chiffres ──────────────────────────────────────────────────────────
        $encaisse = fn (Carbon $from, Carbon $to) => (float) Paiement::query()
            ->where('statut', 'recu')
            ->whereBetween('date_paiement', [$from->toDateString(), $to->toDateString()])
            ->sum('montant');

        $nonSoldees = FactureFilters::dues(Facture::query());
        $reste = (float) (clone $nonSoldees)->selectRaw('coalesce(sum(' . FactureFilters::SQL_RESTE . '), 0) as r')->value('r');
        $sans = ReservationFilters::sansFacture(Reservation::query())->selectRaw('count(*) as n, coalesce(sum(montant_total), 0) as m')->toBase()->first();

        $kpis = [
            'encaisse_mois'           => $encaisse($monthStart, $today),
            // Même période du mois précédent (du 1er au même jour) pour une comparaison honnête
            'encaisse_mois_precedent' => $encaisse($prevStart, $prevSamePoint),
            'reste_a_encaisser'       => round($reste, 2),
            'factures_non_soldees'    => (clone $nonSoldees)->count(),
            'sans_facture'            => ['nombre' => (int) $sans->n, 'montant' => round((float) $sans->m, 2)],
            'reservations_mois'       => Reservation::query()->where('statut', '!=', Reservation::STATUT_ANNULE)
                ->where('created_at', '>=', $monthStart)->count(),
            'visas_en_cours'          => DemandeVisa::query()
                ->whereIn('statut', [DemandeVisa::STATUT_CONSTITUTION, DemandeVisa::STATUT_DEPOSE, DemandeVisa::STATUT_EN_TRAITEMENT])->count(),
            'inscriptions_mois'       => Inscription::query()->where('statut', Inscription::INSCRIT)
                ->where('created_at', '>=', $monthStart)->count(),
            // Ce que l'agence gagne : responsables seulement (les agents ne voient pas la marge)
            'marge_mois'              => in_array($request->user()?->role, ['owner', 'admin', 'super_admin'], true) ? (function () use ($monthStart, $today) {
                $l = \App\Services\VentesDuMois::lignes($monthStart, $today);

                return ['nombre' => $l->count(), 'ventes' => round((float) $l->sum('total'), 2), 'marge' => round((float) $l->whereNotNull('frais')->sum('frais'), 2),
                    'sans_marge' => $l->whereNull('frais')->count()];
            })() : null,
            // Pour la checklist « Premiers pas »
            'clients_total'           => Client::query()->count(),
            'has_reservations'        => Reservation::query()->exists() || Inscription::query()->exists(),
        ];

        // ── À faire : prochains départs (vol, hôtel, voiture) ────────────────
        $from = $today->toDateString();
        $to = $today->copy()->addDays(7)->toDateString();
        $departs = Reservation::query()
            ->with(['client:id,nom,prenom,telephone', 'flightDetails', 'hotelDetails', 'carDetails'])
            ->where('statut', '!=', Reservation::STATUT_ANNULE)
            ->where(fn ($w) => $w
                ->whereHas('flightDetails', fn ($d) => $d->whereBetween('date_depart', [$from, $to]))
                ->orWhereHas('hotelDetails', fn ($d) => $d->whereBetween('date_arrivee', [$from, $to]))
                ->orWhereHas('carDetails', fn ($d) => $d->whereBetween('date_prise', [$from, $to]))
                ->orWhereBetween('date_depart', [$from, $to]))
            ->limit(30)
            ->get()
            ->map(function (Reservation $r) {
                // Vol : trajet (de / vers) affiché avec une icône ; hôtel / voiture : libellé
                $fd = $r->flightDetails;
                [$date, $detail, $trajet] = match (true) {
                    (bool) $fd?->date_depart              => [$fd->date_depart, null, ['de' => $fd->ville_depart, 'vers' => $fd->ville_arrivee]],
                    (bool) $r->hotelDetails?->date_arrivee => [$r->hotelDetails->date_arrivee, $r->hotelDetails->etablissement, null],
                    (bool) $r->carDetails?->date_prise     => [$r->carDetails->date_prise, $r->carDetails->vehicule, null],
                    default                                 => [$r->date_depart, null, ['de' => $r->ville_depart, 'vers' => $r->ville_arrivee]],
                };
                if ($trajet && ! $trajet['de'] && ! $trajet['vers']) {
                    $trajet = null;
                }
                return [
                    'id'        => $r->id,
                    'reference' => $r->reference,
                    'type'      => $r->type,
                    'date'      => $date ? Carbon::parse($date)->toDateString() : null,
                    'detail'    => $detail ?: null,
                    'trajet'    => $trajet,
                    'client'    => $r->client ? trim(($r->client->prenom ?? '') . ' ' . ($r->client->nom ?? '')) : null,
                    'telephone' => $r->client?->telephone,
                ];
            })
            ->filter(fn ($x) => $x['date'] && $x['date'] >= $from && $x['date'] <= $to)
            ->sortBy('date')->values()->take(6)->all();

        // ── À faire : prochains départs de voyages (14 jours) ────────────────
        $voyages = VoyageDepart::query()->with('voyage:id,nom,deleted_at')
            ->where('statut', '!=', VoyageDepart::ANNULE)
            ->whereBetween('date_depart', [$from, $today->copy()->addDays(14)->toDateString()])
            ->withSum(['inscriptions as prises' => fn ($q) => $q->where('statut', Inscription::INSCRIT)], 'nb_places')
            ->orderBy('date_depart')->limit(6)->get()
            ->map(fn (VoyageDepart $d) => [
                'id' => $d->id, 'nom' => $d->voyage?->nom, 'date' => $d->date_depart->toDateString(),
                'prises' => (int) $d->prises, 'places' => $d->places,
            ])->all();

        // ── À faire : factures à relancer (les plus anciennes d'abord) ───────
        $withClient = fn ($c) => $c->withTrashed()->select('id', 'nom', 'prenom', 'telephone');
        $relances = (clone $nonSoldees)
            ->select('factures.*')
            ->selectRaw(FactureFilters::SQL_PAYE . ' as paye_calc')
            ->with(['reservation:id,client_id,reference', 'reservation.client' => $withClient,
                    'demandeVisa:id,client_id,reference', 'demandeVisa.client' => $withClient,
                    'inscription:id,client_id,reference', 'inscription.client' => $withClient,
                    'dossier:id,client_id,reference', 'dossier.client' => $withClient])
            ->orderByRaw('coalesce(date_facture, created_at)')
            ->limit(5)
            ->get()
            ->map(function (Facture $f) use ($today) {
                $client = $f->reservation?->client ?? $f->demandeVisa?->client ?? $f->inscription?->client ?? $f->dossier?->client;
                $emise = Carbon::parse($f->date_facture ?? $f->created_at);
                return [
                    'id'        => $f->id,
                    'numero'    => $f->numero,
                    'client'    => $client ? trim(($client->prenom ?? '') . ' ' . ($client->nom ?? '')) : null,
                    'telephone' => $client?->telephone,
                    'total'     => (float) $f->montant_total,
                    'reste'     => round((float) $f->montant_total - (float) $f->paye_calc, 2),
                    'jours'     => (int) $emise->diffInDays($today),
                ];
            })->all();

        // ── À faire : visas à déposer avant un départ proche ─────────────────
        $visasADeposer = DemandeVisa::query()
            ->where('statut', DemandeVisa::STATUT_CONSTITUTION)
            ->whereBetween('date_voyage', [$from, $today->copy()->addDays(21)->toDateString()])
            ->count();
        $visasDecision = DemandeVisa::query()
            ->whereIn('statut', [DemandeVisa::STATUT_DEPOSE, DemandeVisa::STATUT_EN_TRAITEMENT])->count();

        // ── Encaissements des 12 derniers mois ────────────────────────────────
        $debut12 = $today->copy()->subMonthsNoOverflow(11)->startOfMonth();
        $parMois = Paiement::query()
            ->where('statut', 'recu')
            ->where('date_paiement', '>=', $debut12->toDateString())
            ->selectRaw("DATE_FORMAT(date_paiement, '%Y-%m') as mois, SUM(montant) as total")
            ->groupBy('mois')->pluck('total', 'mois');
        $serie = [];
        for ($i = 11; $i >= 0; $i--) {
            $m = $today->copy()->startOfMonth()->subMonthsNoOverflow($i);
            $serie[] = ['mois' => $m->format('Y-m'), 'label' => $m->translatedFormat('M'), 'value' => (float) ($parMois[$m->format('Y-m')] ?? 0)];
        }

        return response()->json([
            'kpis'    => $kpis,
            'a_faire' => [
                'departs'          => $departs,
                'voyages'          => $voyages,
                'relances'         => $relances,
                'visas_a_deposer'  => $visasADeposer,
                'visas_decision'   => $visasDecision,
            ],
            'series'  => ['encaissements_12_mois' => $serie],
        ]);
    }

    /**
     * Ce que chaque membre a fait sur un mois (responsables seulement) : ventes enregistrées,
     * montant vendu, argent encaissé et clients ajoutés. Mêmes définitions que les cartes
     * « Vendu ce mois » et « Encaissé ce mois » : le total de l'équipe leur est égal.
     * Ce qui n'a pas d'auteur connu (fiches d'avant le suivi, imports, ancien membre) est compté à part.
     */
    public function equipe(Request $request)
    {
        $request->validate(['mois' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']], ['mois.regex' => 'Mois au format AAAA-MM.']);
        $agence = current_agency();
        abort_unless($agence, 404);

        $today = Carbon::today();
        $debut = $request->filled('mois') ? Carbon::createFromFormat('!Y-m', $request->input('mois'))->startOfMonth() : $today->copy()->startOfMonth();
        $fin = $debut->copy()->endOfMonth()->min($today);

        $vide = ['ventes' => 0, 'vendu' => 0.0, 'encaisse' => 0.0, 'clients' => 0];
        $parMembre = []; // id du membre (0 : sans auteur connu) => chiffres
        $ajouter = function ($id, string $cle, float $valeur) use (&$parMembre, $vide) {
            $k = $id !== null ? (int) $id : 0;
            $parMembre[$k] ??= $vide;
            $parMembre[$k][$cle] += $valeur;
        };

        if ($debut->lte($fin)) {
            foreach (\App\Services\VentesDuMois::lignes($debut, $fin) as $l) {
                $ajouter($l['createur_id'], 'ventes', 1);
                $ajouter($l['createur_id'], 'vendu', (float) $l['total']);
            }
            Paiement::query()->where('statut', 'recu')
                ->whereBetween('date_paiement', [$debut->toDateString(), $fin->toDateString()])
                ->selectRaw('user_id, SUM(montant) as m')->groupBy('user_id')->toBase()->get()
                ->each(fn ($r) => $ajouter($r->user_id, 'encaisse', (float) $r->m));
            Client::query()->whereBetween('created_at', [$debut->copy()->startOfDay(), $fin->copy()->endOfDay()])
                ->selectRaw('created_by, COUNT(*) as n')->groupBy('created_by')->toBase()->get()
                ->each(fn ($r) => $ajouter($r->created_by, 'clients', (float) $r->n));
        }

        // Un auteur qui n'est pas (ou plus) dans l'équipe compte avec « sans auteur connu »
        $membres = User::query()->where('agency_id', $agence->id)->get(['id', 'prenom', 'nom', 'photo_path', 'actif']);
        $ids = $membres->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach (array_keys($parMembre) as $id) {
            if ($id !== 0 && ! in_array($id, $ids, true)) {
                foreach ($parMembre[$id] as $cle => $valeur) {
                    $ajouter(null, $cle, $valeur);
                }
                unset($parMembre[$id]);
            }
        }

        $chiffres = fn (array $c) => ['ventes' => (int) $c['ventes'], 'vendu' => round($c['vendu'], 2), 'encaisse' => round($c['encaisse'], 2), 'clients' => (int) $c['clients']];
        $total = $vide;
        foreach ($parMembre as $c) {
            foreach ($c as $cle => $valeur) {
                $total[$cle] += $valeur;
            }
        }
        $sans = $parMembre[0] ?? null;

        return response()->json([
            'mois' => $debut->format('Y-m'),
            'du' => $debut->toDateString(),
            'au' => $fin->toDateString(),
            // Les membres actifs, et les désactivés qui ont fait quelque chose ce mois-là ; nom et photo seulement
            'membres' => $membres->filter(fn (User $u) => $u->actif || isset($parMembre[(int) $u->id]))
                ->map(fn (User $u) => ['id' => $u->id, 'prenom' => $u->prenom, 'nom' => $u->nom, 'photo_url' => $u->photo_url, 'actif' => (bool) $u->actif]
                    + $chiffres($parMembre[(int) $u->id] ?? $vide))
                ->sortBy([['vendu', 'desc'], ['encaisse', 'desc'], ['ventes', 'desc'], ['prenom', 'asc']])
                ->values(),
            'sans_auteur' => $sans && array_filter($sans) !== [] ? $chiffres($sans) : null,
            'total' => $chiffres($total),
        ]);
    }
}
