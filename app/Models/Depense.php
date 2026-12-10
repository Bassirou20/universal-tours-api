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
        'depart_id',
        'notes',
    ];

    /** Dépense tenue par l'application (ex. achat d'une réservation) : non modifiable à la main. */
    public function estAutomatique(): bool
    {
        return $this->source === \App\Services\ReservationDepenseService::SOURCE;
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
}
