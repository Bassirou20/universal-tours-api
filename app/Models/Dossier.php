<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dossier d'un client : ses réservations, demandes de visa et inscriptions pour un même
 * voyage. Chaque élément garde sa facture ; le dossier additionne (voir App\Services\Dossiers).
 * Sa facture unique, si elle existe, regroupe ces factures (voir App\Services\FactureDossier).
 */
class Dossier extends Model
{
    use BelongsToAgency, LogsActivity, GardeLeCreateur;

    protected $fillable = ['agency_id', 'client_id', 'reference', 'titre', 'notes', 'created_by'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function visas(): HasMany
    {
        return $this->hasMany(DemandeVisa::class);
    }

    public function inscriptions(): HasMany
    {
        return $this->hasMany(Inscription::class);
    }

    /** Facture unique du dossier (la dernière, annulées comprises). */
    public function factures(): HasMany
    {
        return $this->hasMany(Facture::class)->where('nature', Facture::GROUPE);
    }

    /** La facture du dossier en cours, s'il y en a une. */
    public function factureActive(): ?Facture
    {
        return $this->factures()->where('statut', '!=', 'annule')->latest('id')->first();
    }
}
