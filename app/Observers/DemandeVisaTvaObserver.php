<?php

namespace App\Observers;

use App\Models\DemandeVisa;
use App\Services\TvaDepenseService;

/** Tient à jour la TVA à reverser d'une demande de visa (après la transaction). */
class DemandeVisaTvaObserver
{
    public bool $afterCommit = true;

    public function saved(DemandeVisa $demande): void
    {
        TvaDepenseService::syncVisa($demande->fresh() ?? $demande);
    }

    public function deleted(DemandeVisa $demande): void
    {
        TvaDepenseService::syncVisa($demande);
    }

    public function restored(DemandeVisa $demande): void
    {
        TvaDepenseService::syncVisa($demande);
    }
}
