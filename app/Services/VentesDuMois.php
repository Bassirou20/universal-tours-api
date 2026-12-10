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

    /** @return Collection<int, array> lignes triées par date */
    public static function lignes(Carbon $debut, Carbon $fin): Collection
    {
        $entre = [$debut->copy()->startOfDay(), $fin->copy()->endOfDay()];
        $nom = fn ($p) => trim(($p?->prenom ?? '') . ' ' . ($p?->nom ?? ''));

        $resas = Reservation::query()->where('statut', Reservation::STATUT_CONFIRME)->whereBetween('created_at', $entre)
            ->with(['client' => fn ($q) => $q->withTrashed(), 'participants', 'flightDetails', 'hotelDetails', 'carDetails', 'assuranceDetails', 'factures.paiements'])
            ->get()->map(function (Reservation $r) use ($nom) {
                $gens = $r->participants->sortBy('id')->map($nom)->filter()->values();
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
            });

        $visas = DemandeVisa::query()->where('statut', '!=', DemandeVisa::STATUT_ANNULE)->whereBetween('created_at', $entre)
            ->with(['client' => fn ($q) => $q->withTrashed(), 'demandeurs', 'factures.paiements'])
            ->get()->map(function (DemandeVisa $d) use ($nom) {
                $n = max(1, $d->demandeurs->count());

                return self::ligne($d->created_at, $d->reference, 'Visa', $d->client, $d->demandeurs->sortBy('position')->map($nom)->filter()->values(),
                    'Visa ' . $d->pays_destination, null, (float) $d->frais_consulaires * $n, (float) $d->frais_service * $n, (float) $d->montant_total, $d->factures, false, $d->created_by, (float) $d->montant_tva);
            });

        $inscriptions = Inscription::query()->where('statut', Inscription::INSCRIT)->whereBetween('created_at', $entre)
            ->with(['client' => fn ($q) => $q->withTrashed(), 'voyageurs', 'depart.voyage', 'factures.paiements'])
            ->get()->map(fn (Inscription $i) => self::ligne($i->created_at, $i->reference, 'Voyage', $i->client, $i->voyageurs->sortBy('position')->map($nom)->filter()->values(),
                trim(($i->depart?->voyage?->nom ?? 'Voyage') . ($i->depart?->date_depart ? ' du ' . Carbon::parse($i->depart->date_depart)->format('d/m/Y') : '')),
                null, null, null, (float) $i->montant_du, $i->factures, true, $i->created_by));

        return $resas->concat($visas)->concat($inscriptions)->sortBy(fn ($l) => $l['date'] . ' ' . $l['numero'])->values();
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
