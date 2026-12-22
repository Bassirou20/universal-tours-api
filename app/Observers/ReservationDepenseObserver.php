<?php

namespace App\Observers;

use App\Models\Reservation;
use App\Services\CotationDepenseService;
use App\Services\ReservationDepenseService;
use App\Services\TvaDepenseService;

/**
 * Tient à jour la dépense d'achat (montant hors fees) d'une réservation.
 * Exécuté APRÈS la validation de la transaction : les détails (compagnie,
 * trajet, assurance) enregistrés dans la même transaction sont alors disponibles,
 * et rien n'est écrit si l'enregistrement de la réservation échoue.
 */
class ReservationDepenseObserver
{
    public bool $afterCommit = true;

    public function saved(Reservation $reservation): void
    {
        $fraiche = $reservation->fresh() ?? $reservation;
        ReservationDepenseService::sync($fraiche);
        // TVA facturée au client : à reverser au Trésor public
        TvaDepenseService::syncReservation($fraiche);
        if ($reservation->wasChanged('statut') && $reservation->statut === Reservation::STATUT_ANNULE) {
            CotationDepenseService::retirerImpayees($reservation);
        }
    }

    public function deleted(Reservation $reservation): void
    {
        ReservationDepenseService::supprimer($reservation);
        TvaDepenseService::syncReservation($reservation);
        CotationDepenseService::retirerImpayees($reservation);
    }

    public function restored(Reservation $reservation): void
    {
        ReservationDepenseService::sync($reservation);
        TvaDepenseService::syncReservation($reservation);
    }
}
