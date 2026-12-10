<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;

/**
 * Détails d'une location de voiture (1 ligne par réservation).
 */
class ReservationCarDetail extends Model
{
    use BelongsToAgency;

    protected $fillable = [
        'agency_id',
        'reservation_id',
        'vehicule',
        'date_prise',
        'date_restitution',
        'lieu_prise',
        'lieu_restitution',
        'nb_vehicules',
        'avec_chauffeur',
        'numero_confirmation',
    ];

    protected $casts = [
        'date_prise'       => 'date:Y-m-d',
        'date_restitution' => 'date:Y-m-d',
        'nb_vehicules'     => 'integer',
        'avec_chauffeur'   => 'boolean',
    ];

    protected $appends = ['nb_jours'];

    public function reservation()
    {
        return $this->belongsTo(Reservation::class);
    }

    /** Nombre de jours de location (au moins 1 ; prise et restitution le même jour = 1 jour). */
    public function getNbJoursAttribute(): int
    {
        if (! $this->date_prise || ! $this->date_restitution) {
            return 1;
        }

        return max(1, (int) $this->date_prise->diffInDays($this->date_restitution));
    }
}
