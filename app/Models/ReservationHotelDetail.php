<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;

/**
 * Détails d'une réservation d'hôtel (1 ligne par réservation).
 */
class ReservationHotelDetail extends Model
{
    use BelongsToAgency;

    protected $fillable = [
        'agency_id',
        'reservation_id',
        'etablissement',
        'ville',
        'date_arrivee',
        'date_depart',
        'nb_chambres',
        'type_chambre',
        'pension',
        'numero_confirmation',
    ];

    protected $casts = [
        'date_arrivee' => 'date:Y-m-d',
        'date_depart'  => 'date:Y-m-d',
        'nb_chambres'  => 'integer',
    ];

    protected $appends = ['nb_nuits'];

    public function reservation()
    {
        return $this->belongsTo(Reservation::class);
    }

    /** Nombre de nuits (au moins 1). */
    public function getNbNuitsAttribute(): int
    {
        if (! $this->date_arrivee || ! $this->date_depart) {
            return 1;
        }

        return max(1, (int) $this->date_arrivee->diffInDays($this->date_depart));
    }
}
