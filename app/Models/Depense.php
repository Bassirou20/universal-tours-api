<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Depense extends Model
{
    use HasFactory, LogsActivity, BelongsToAgency, GardeLeCreateur;

     protected $fillable = [
        'agency_id',
        'date_depense',
        'categorie',
        'libelle',
        'fournisseur_nom',
        'reference',
        'montant',
        'mode_paiement',
        'statut',
        'reservation_id',
        'demande_visa_id',
        'depart_id',
        'notes',
    ];

    /** Dépense tenue par l'application (achat d'une réservation, TVA à reverser) : non modifiable à la main. */
    public function estAutomatique(): bool
    {
        return in_array($this->source, [\App\Services\ReservationDepenseService::SOURCE, \App\Services\TvaDepenseService::SOURCE], true);
    }

    public function estTva(): bool
    {
        return $this->source === \App\Services\TvaDepenseService::SOURCE;
    }

    protected $casts = [
        'date_depense' => 'date',
        'montant' => 'decimal:2',
    ];

    /** Dépense d'un départ de voyage. */
    public function depart()
    {
        return $this->belongsTo(VoyageDepart::class, 'depart_id')->withTrashed();
    }

    public function reservation()
    {
        return $this->belongsTo(Reservation::class);
    }

    /** Demande de visa dont c'est la TVA à reverser. */
    public function demandeVisa()
    {
        return $this->belongsTo(DemandeVisa::class)->withTrashed();
    }
}
