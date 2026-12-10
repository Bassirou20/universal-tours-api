<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Paiement d'abonnement d'une agence au SaaS (flux agence → Hironda).
 *
 * Volontairement SANS le trait BelongsToAgency : ce modèle est manipulé
 * dans des contextes hors-tenant — webhook public (aucun user authentifié) et
 * super-admin (vue cross-agences). Le scoping se fait explicitement via
 * agency_id quand nécessaire.
 */
class SubscriptionPayment extends Model
{
    use HasFactory;

    public const STATUS_PENDING  = 'pending';
    public const STATUS_PAID     = 'paid';
    public const STATUS_FAILED   = 'failed';
    public const STATUS_CANCELED = 'canceled';

    public const PROVIDER_MANUAL = 'manual';
    /** Paiement de test (local uniquement) : aucun argent ne circule. */
    public const PROVIDER_FAKE   = 'fake';

    protected $fillable = [
        'agency_id',
        'plan',
        'amount',
        'currency',
        'cycle_months',
        'provider',
        'reference',
        'provider_ref',
        'status',
        'paid_at',
        'meta',
        'initiated_by',
    ];

    protected $casts = [
        'amount'       => 'integer',
        'cycle_months' => 'integer',
        'paid_at'      => 'datetime',
        'meta'         => 'array',
    ];

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }
}
