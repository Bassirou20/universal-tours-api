<?php

namespace App\Observers;

use App\Models\Reservation;
use App\Services\EncaissementService;
use App\Services\FacturationService;
use App\Services\NotificationService;

class ReservationObserver
{
    /**
     * Déclenché APRÈS création — quelle que soit la branche du contrôleur.
     */
    public function created(Reservation $reservation): void
    {
        $reservation->loadMissing('client');
        $clientName = trim((optional($reservation->client)->prenom ?? '') . ' ' . (optional($reservation->client)->nom ?? ''));

        NotificationService::notifyAll(
            type:  'reservation_created',
            title: "Nouvelle réservation, {$reservation->reference}",
            body:  implode(', ', array_filter([$clientName ?: null, $reservation->type_label])),
            url:   "/reservations/{$reservation->id}",
            data:  ['reservation_id' => $reservation->id],
        );
    }

    /** Avant d'écrire : un prix sous ce qui est payé, ou une annulation qui oublierait l'argent reçu, sont refusés. */
    public function updating(Reservation $reservation): void
    {
        if (abs((float) $reservation->montant_total - (float) $reservation->getOriginal('montant_total')) > 0.01) {
            FacturationService::verifierPrix($reservation, (float) $reservation->montant_total);
        }
        if ($reservation->isDirty('statut') && $reservation->statut === Reservation::STATUT_ANNULE && ! FacturationService::$annulation) {
            $net = (float) \App\Models\Paiement::whereIn('facture_id', $reservation->factures()->where('nature', \App\Models\Facture::DOSSIER)->select('id'))->where('statut', 'recu')->sum('montant');
            if ($net > 0.5) {
                EncaissementService::refus('Le client a payé ' . EncaissementService::money($net) . ' : utilisez « Annuler » pour lui rendre cet argent.', ['code' => 'retour_requis', 'montant' => $net]);
            }
        }
    }

    /**
     * Déclenché APRÈS update — on détecte les transitions de statut.
     */
    public function updated(Reservation $reservation): void
    {
        if ($reservation->wasChanged(['montant_total', 'montant_taxes', 'montant_sous_total'])) {
            FacturationService::suivrePrix($reservation);
        }
        if ($reservation->wasChanged('statut') && $reservation->statut === Reservation::STATUT_ANNULE && ! FacturationService::$annulation) {
            $reservation->factures()->where('nature', \App\Models\Facture::DOSSIER)->where('statut', '!=', 'annule')->get()
                ->each(fn ($f) => $f->update(['statut' => 'annule', 'motif_annulation' => 'Réservation annulée', 'annulee_le' => now(), 'annulee_par' => auth()->id()]));
        }
        if (!$reservation->wasChanged('statut')) return;

        $newStatut = $reservation->statut;
        $reservation->loadMissing('client');
        $clientName = trim((optional($reservation->client)->prenom ?? '') . ' ' . (optional($reservation->client)->nom ?? ''));
        $url = "/reservations/{$reservation->id}";

        if ($newStatut === Reservation::STATUT_CONFIRME) {
            NotificationService::notifyAll(
                type:  'reservation_confirmed',
                title: "Réservation confirmée, {$reservation->reference}",
                body:  $clientName ?: null,
                url:   $url,
                data:  ['reservation_id' => $reservation->id],
            );
        } elseif ($newStatut === Reservation::STATUT_ANNULE) {
            NotificationService::notifyAll(
                type:  'reservation_cancelled',
                title: "Réservation annulée, {$reservation->reference}",
                body:  $clientName ?: null,
                url:   $url,
                data:  ['reservation_id' => $reservation->id],
            );
        }
    }
}
