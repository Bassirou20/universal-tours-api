<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReservationEvisaDetail extends Model
{
    use BelongsToAgency;

    /* ── Cycle de vie consulaire (distinct du statut de réservation) ─────────── */
    public const STATUT_CONSTITUTION  = 'constitution';   // Dossier en cours de constitution
    public const STATUT_DEPOSE        = 'depose';         // Déposé au consulat / à l'ambassade
    public const STATUT_EN_TRAITEMENT = 'en_traitement';  // En cours d'instruction
    public const STATUT_ACCORDE       = 'accorde';        // Visa accordé
    public const STATUT_REFUSE        = 'refuse';         // Visa refusé
    public const STATUT_RESTITUE      = 'restitue';       // Passeport restitué au client

    public const STATUTS = [
        self::STATUT_CONSTITUTION,
        self::STATUT_DEPOSE,
        self::STATUT_EN_TRAITEMENT,
        self::STATUT_ACCORDE,
        self::STATUT_REFUSE,
        self::STATUT_RESTITUE,
    ];

    protected $fillable = [
        'agency_id',
        'reservation_id',
        'pays_destination',
        'type_visa',
        'date_voyage',
        'duree_sejour',
        'evisa_statut',
    ];

    protected $casts = [
        'date_voyage' => 'date',
    ];

    protected $attributes = [
        'evisa_statut' => self::STATUT_CONSTITUTION,
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }
}
