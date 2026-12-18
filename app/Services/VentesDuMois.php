<?php

namespace App\Services;

use App\Models\DemandeVisa;
use App\Models\Inscription;
use App\Models\Reservation;
use App\Support\FactureFilters;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Les ventes d'un mois, une ligne par vente : réservations confirmées, demandes de visa et
 * inscriptions aux voyages, avec ce qui a été reçu par moyen de paiement et ce qui reste dû.
 * Sert à l'état des ventes (Excel), à la marge du tableau de bord et au bloc « Équipe ».
 */
class VentesDuMois
{
    public const MODES = [
        'especes' => 'especes', 'cheque' => 'cheque',
        'wave' => 'mobile', 'orange_money' => 'mobile', 'free_money' => 'mobile',
        'virement' => 'virement_carte', 'carte' => 'virement_carte', 'avoir' => 'avoir',
    ];
    private const TYPES = ['billet_avion' => "Billet d'avion", 'assurance' => 'Assurance', 'hotel' => 'Hôtel', 'voiture' => 'Voiture', 'evisa' => 'Visa', 'forfait' => 'Forfait', 'evenement' => 'Événement'];

    private const AVEC_RESA = ['participants', 'flightDetails', 'hotelDetails', 'carDetails', 'assuranceDetails', 'factures.paiements'];
    private const AVEC_VISA = ['demandeurs', 'factures.paiements'];
    private const AVEC_INSCRIPTION = ['voyageurs', 'depart.voyage', 'factures.paiements'];

    /** @return Collection<int, array> lignes triées par date */
    public static function lignes(Carbon $debut, Carbon $fin): Collection
    {
        $entre = [$debut->copy()->startOfDay(), $fin->copy()->endOfDay()];
        $client = ['client' => fn ($q) => $q->withTrashed()];

        $resas = Reservation::query()->where('statut', Reservation::STATUT_CONFIRME)->whereBetween('created_at', $entre)
            ->with($client + self::AVEC_RESA)->get()->map(fn (Reservation $r) => self::deResa($r));
        $visas = DemandeVisa::query()->where('statut', '!=', DemandeVisa::STATUT_ANNULE)->whereBetween('created_at', $entre)
            ->with($client + self::AVEC_VISA)->get()->map(fn (DemandeVisa $d) => self::deVisa($d));
        $inscriptions = Inscription::query()->where('statut', Inscription::INSCRIT)->whereBetween('created_at', $entre)
            ->with($client + self::AVEC_INSCRIPTION)->get()->map(fn (Inscription $i) => self::deInscription($i));

        return $resas->concat($visas)->concat($inscriptions)->sortBy(fn ($l) => $l['date'] . ' ' . $l['numero'])->values();
    }

    /**
     * Totaux par mois (AAAA-MM) des ventes d'une période, calculés par la base : mêmes ventes et
     * mêmes règles que lignes() (nombre, prix de vente, frais de l'agence quand ils sont connus,
     * ventes dont la marge n'est pas connue). Sert au chiffre d'affaires mensuel et annuel.
     *
     * @return array<string, array{ventes: int, chiffre: float, marge: float, sans_marge: int}>
     */
    public static function totauxParMois(Carbon $debut, Carbon $fin): array
    {
        $entre = [$debut->copy()->startOfDay(), $fin->copy()->endOfDay()];
        $mois = "DATE_FORMAT(created_at, '%Y-%m')";
        // Comme deResa() : sans frais ni prix d'achat distinct du prix de vente, la marge n'est pas connue
        $inconnue = '(COALESCE(montant_taxes, 0) <= 0 AND (COALESCE(montant_sous_total, 0) <= 0'
            . ' OR ABS(COALESCE(montant_sous_total, 0) - COALESCE(montant_total, 0)) < 1))';

        $requetes = [
            Reservation::query()->where('statut', Reservation::STATUT_CONFIRME)->whereBetween('created_at', $entre)
                ->selectRaw("$mois as mois, COUNT(*) as n, COALESCE(SUM(montant_total), 0) as chiffre,"
                    . " COALESCE(SUM(CASE WHEN $inconnue THEN 0 ELSE COALESCE(montant_taxes, 0) END), 0) as marge,"
                    . " COALESCE(SUM(CASE WHEN $inconnue THEN 1 ELSE 0 END), 0) as sans_marge"),
            // Visa : frais de service par demandeur (au moins un), comme deVisa()
            DemandeVisa::query()->where('demandes_visa.statut', '!=', DemandeVisa::STATUT_ANNULE)->whereBetween('demandes_visa.created_at', $entre)
                ->leftJoinSub(\Illuminate\Support\Facades\DB::table('demandes_visa_demandeurs')->selectRaw('demande_visa_id, COUNT(*) as nb')->groupBy('demande_visa_id'),
                    'dvd', 'dvd.demande_visa_id', '=', 'demandes_visa.id')
                ->selectRaw("DATE_FORMAT(demandes_visa.created_at, '%Y-%m') as mois, COUNT(*) as n, COALESCE(SUM(demandes_visa.montant_total), 0) as chiffre,"
                    . ' COALESCE(SUM(COALESCE(demandes_visa.frais_service, 0) * GREATEST(1, COALESCE(dvd.nb, 0))), 0) as marge, 0 as sans_marge'),
            // Voyage : la marge d'une inscription n'est pas connue
            Inscription::query()->where('statut', Inscription::INSCRIT)->whereBetween('created_at', $entre)
                ->selectRaw("$mois as mois, COUNT(*) as n, COALESCE(SUM(montant_du), 0) as chiffre, 0 as marge, COUNT(*) as sans_marge"),
        ];

        $totaux = [];
        foreach ($requetes as $q) {
            foreach ($q->groupBy('mois')->toBase()->get() as $r) {
                $t = $totaux[$r->mois] ?? ['ventes' => 0, 'chiffre' => 0.0, 'marge' => 0.0, 'sans_marge' => 0];
                $totaux[$r->mois] = [
                    'ventes' => $t['ventes'] + (int) $r->n,
                    'chiffre' => $t['chiffre'] + (float) $r->chiffre,
                    'marge' => $t['marge'] + (float) $r->marge,
                    'sans_marge' => $t['sans_marge'] + (int) $r->sans_marge,
                ];
            }
        }
        ksort($totaux);

        return $totaux;
    }

    /**
     * Les dernières ventes enregistrées, toutes sortes confondues (tableau de bord), les plus récentes
     * d'abord. Mêmes lignes que l'état des ventes, avec de quoi ouvrir la fiche.
     */
    public static function dernieres(int $n = 6): Collection
    {
        $recentes = fn ($q) => $q->orderByDesc('created_at')->orderByDesc('id')->limit($n)->get();
        $client = ['client' => fn ($q) => $q->withTrashed()];

        return collect()
            ->concat($recentes(Reservation::query()->where('statut', Reservation::STATUT_CONFIRME)->with($client + self::AVEC_RESA))
                ->map(fn (Reservation $r) => self::deResa($r) + ['kind' => 'reservation', 'id' => $r->id, 'code' => $r->type, 'quand' => $r->created_at]))
            ->concat($recentes(DemandeVisa::query()->where('statut', '!=', DemandeVisa::STATUT_ANNULE)->with($client + self::AVEC_VISA))
                ->map(fn (DemandeVisa $d) => self::deVisa($d) + ['kind' => 'visa', 'id' => $d->id, 'code' => 'evisa', 'quand' => $d->created_at]))
            ->concat($recentes(Inscription::query()->where('statut', Inscription::INSCRIT)->with($client + self::AVEC_INSCRIPTION))
                ->map(fn (Inscription $i) => self::deInscription($i) + ['kind' => 'inscription', 'id' => $i->id, 'code' => 'voyage', 'quand' => $i->created_at]))
            ->sortByDesc(fn ($l) => $l['quand']->format('Y-m-d H:i:s') . sprintf('%010d', $l['id']))
            ->take($n)->values();
    }

    private static function nom($p): string
    {
        return trim(($p?->prenom ?? '') . ' ' . ($p?->nom ?? ''));
    }

    private static function deResa(Reservation $r): array
    {
        $gens = $r->participants->sortBy('id')->map(fn ($p) => self::nom($p))->filter()->values();
        $v = $r->flightDetails;
        $libelle = match ($r->type) {
            'billet_avion' => trim(implode('-', array_filter([$v?->ville_depart, $v?->ville_arrivee]))) ?: ($v?->compagnie ?? ''),
            'hotel' => (string) $r->hotelDetails?->etablissement,
            'voiture' => (string) $r->carDetails?->vehicule,
            'assurance' => (string) $r->assuranceDetails?->libelle,
            default => '',
        };
        $achat = (float) $r->montant_sous_total;
        $frais = (float) $r->montant_taxes;

        return self::ligne($r->created_at, $r->reference, self::TYPES[$r->type] ?? $r->type, $r->client, $gens, $libelle,
            $v?->pnr, $achat, $frais, (float) $r->montant_total, $r->factures,
            // Sans frais ni prix d'achat distinct (hôtel, voiture saisis au seul prix de vente), la marge n'est pas connue
            $frais <= 0 && ($achat <= 0 || abs($achat - (float) $r->montant_total) < 1), $r->created_by, (float) $r->montant_tva);
    }

    private static function deVisa(DemandeVisa $d): array
    {
        $n = max(1, $d->demandeurs->count());

        return self::ligne($d->created_at, $d->reference, 'Visa', $d->client, $d->demandeurs->sortBy('position')->map(fn ($p) => self::nom($p))->filter()->values(),
            'Visa ' . $d->pays_destination, null, (float) $d->frais_consulaires * $n, (float) $d->frais_service * $n, (float) $d->montant_total, $d->factures, false, $d->created_by, (float) $d->montant_tva);
    }

    private static function deInscription(Inscription $i): array
    {
        return self::ligne($i->created_at, $i->reference, 'Voyage', $i->client, $i->voyageurs->sortBy('position')->map(fn ($p) => self::nom($p))->filter()->values(),
            trim(($i->depart?->voyage?->nom ?? 'Voyage') . ($i->depart?->date_depart ? ' du ' . Carbon::parse($i->depart->date_depart)->format('d/m/Y') : '')),
            null, null, null, (float) $i->montant_du, $i->factures, true, $i->created_by);
    }

    private static function ligne($date, ?string $numero, string $type, $client, Collection $gens, string $libelle, ?string $pnr,
        ?float $achat, ?float $frais, float $total, Collection $factures, bool $margeInconnue, ?int $createur = null, float $tva = 0): array
    {
        // Ce qui a été reçu, par moyen ; les remboursements se déduisent de leur moyen
        $actives = $factures->reject(fn ($f) => in_array($f->statut, FactureFilters::INACTIVES, true));
        $recu = array_fill_keys(array_unique(array_values(self::MODES)), 0.0) + ['autre' => 0.0];
        foreach ($factures->where('statut', '!=', 'annule') as $f) {
            foreach ($f->paiements->where('statut', 'recu') as $p) {
                $recu[self::MODES[$p->mode_paiement] ?? 'autre'] += (float) $p->montant;
            }
        }
        $paye = array_sum($recu);
        $contact = (string) ($client?->telephone ?? '');
        $client = $client ? trim(($client->prenom ?? '') . ' ' . ($client->nom ?? '')) : '';

        return [
            'date' => Carbon::parse($date)->toDateString(), 'numero' => (string) $numero, 'type' => $type,
            'client' => $client, 'contact' => $contact,
            'voyageur' => $gens->first() ?? $client, 'autres_voyageurs' => $gens->slice(1)->implode(', '),
            'libelle' => $libelle, 'pnr' => $pnr ?: '', 'achat' => $achat, 'frais' => $margeInconnue ? null : $frais, 'tva' => $tva, 'total' => $total,
            'recu' => $recu, 'paye' => $paye,
            'reste' => $actives->isEmpty() ? null : max(0, (float) $actives->sum('montant_total') - $paye),
            'remarque' => $actives->isEmpty() ? 'Sans facture : à trier' : '',
            // Le membre qui a enregistré la vente (suivi de l'équipe) ; pas une colonne de l'état Excel
            'createur_id' => $createur,
        ];
    }
}
