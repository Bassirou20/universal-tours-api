<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\Depense;
use App\Models\Reservation;
use App\Support\Tenant;
use Illuminate\Support\Carbon;

/**
 * Le montant hors fees d'une réservation (prix d'achat payé à la compagnie ou à
 * l'assureur) est une dépense de l'agence : seuls les fees sont sa marge.
 *
 * Pour chaque billet d'avion et chaque assurance, une dépense « Achat » liée est
 * tenue à jour automatiquement (source = reservation) :
 *  - créée à l'enregistrement de la réservation, statut « payée » ;
 *  - montant, libellé et fournisseur suivent la réservation (le fournisseur saisi,
 *    sinon la compagnie du billet ou le nom de l'assurance) ;
 *  - statut, mode de paiement, date et notes saisis à la main sont conservés ;
 *  - absente tant que la réservation est un devis (en attente) ;
 *  - supprimée si la réservation est annulée, supprimée ou si l'achat est à 0.
 */
class ReservationDepenseService
{
    public const SOURCE = 'reservation';

    /** Types de réservation dont le prix d'achat est saisi séparément des fees. */
    public const TYPES = [
        Reservation::TYPE_BILLET_AVION => 'achat_billet',
        Reservation::TYPE_ASSURANCE    => 'achat_assurance',
    ];

    public static function sync(Reservation $r): ?Depense
    {
        $categorie = self::TYPES[$r->type] ?? null;
        $achat = round((float) ($r->montant_sous_total ?? 0), 2);
        $existante = self::existante($r);

        // Un devis pas encore accepté n'a rien coûté : l'achat apparaît à la confirmation
        if (! $categorie || $achat <= 0 || in_array($r->statut, [Reservation::STATUT_ANNULE, Reservation::STATUT_EN_ATTENTE], true) || $r->trashed()) {
            $existante?->delete();
            return null;
        }

        $r->loadMissing(['client', 'flightDetails', 'assuranceDetails']);
        $client = $r->client ? trim(($r->client->prenom ?? '') . ' ' . ($r->client->nom ?? '')) : null;
        $fournisseur = trim((string) $r->fournisseur_nom) ?: ($r->type === Reservation::TYPE_BILLET_AVION
            ? ($r->flightDetails?->compagnie ?: $r->compagnie)
            : ($r->assuranceDetails?->libelle ?: null));
        $trajet = $r->flightDetails && ($r->flightDetails->ville_depart || $r->flightDetails->ville_arrivee)
            ? trim(($r->flightDetails->ville_depart ?? '') . ' - ' . ($r->flightDetails->ville_arrivee ?? ''), ' -')
            : null;

        $valeurs = [
            'categorie'       => $categorie,
            'libelle'         => mb_substr(implode(', ', array_filter([
                $r->type === Reservation::TYPE_BILLET_AVION ? 'Achat billet' : 'Achat assurance',
                $r->reference, $trajet, $client,
            ])), 0, 255),
            'fournisseur_nom' => $fournisseur ? mb_substr($fournisseur, 0, 150) : null,
            'reference'       => $r->reference,
            'montant'         => $achat,
        ];

        if ($existante) {
            $existante->fill($valeurs);
            if ($existante->isDirty()) {
                $existante->save();
            }
            return $existante;
        }

        $depense = new Depense($valeurs + [
            'agency_id'     => $r->agency_id,
            'reservation_id'=> $r->id,
            'date_depense'  => Carbon::parse($r->created_at ?? now())->toDateString(),
            'statut'        => 'paye',
            'notes'         => 'Prix d’achat (hors fees) de la réservation, enregistré automatiquement.',
        ]);
        $depense->source = self::SOURCE;
        $depense->save();
        return $depense;
    }

    public static function supprimer(Reservation $r): void
    {
        self::existante($r)?->delete();
    }

    /**
     * Reprise de l'historique : synchronise toutes les réservations concernées,
     * agence par agence (idempotent : relancer ne crée pas de doublon).
     *
     * @return int nombre de dépenses d'achat existantes à la fin
     */
    public static function syncAll(?int $agencyId = null): int
    {
        $total = 0;
        $agences = Agency::query()->when($agencyId, fn ($q) => $q->whereKey($agencyId))->pluck('id');
        foreach ($agences as $id) {
            Tenant::set((int) $id, false);
            try {
                // Sans événements : pas de centaines d'entrées « Dépense créée » dans le journal
                Depense::withoutEvents(fn () => Reservation::query()->withTrashed()
                    ->whereIn('type', array_keys(self::TYPES))
                    ->with(['client', 'flightDetails', 'assuranceDetails'])
                    ->chunkById(200, function ($lot) use (&$total) {
                        foreach ($lot as $r) {
                            if (self::sync($r)) {
                                $total++;
                            }
                        }
                    }));
            } finally {
                Tenant::reset();
            }
        }
        return $total;
    }

    private static function existante(Reservation $r): ?Depense
    {
        return Depense::query()->withoutGlobalScopes()
            ->where('agency_id', $r->agency_id)
            ->where('reservation_id', $r->id)
            ->where('source', self::SOURCE)
            ->first();
    }
}
