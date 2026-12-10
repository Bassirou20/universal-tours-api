<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une date et un montant à payer sur une facture (paiement en plusieurs fois).
 * Rien n'est enregistré sur l'état : payée, partielle, à venir ou en retard se calcule
 * sur l'argent reçu (voir App\Services\Echeancier).
 */
class FactureEcheance extends Model
{
    use BelongsToAgency;

    protected $table = 'facture_echeances';

    protected $fillable = ['agency_id', 'facture_id', 'position', 'date_echeance', 'montant', 'libelle', 'facture_origine_id'];

    protected $casts = [
        'date_echeance' => 'date:Y-m-d',
        'montant'       => 'decimal:2',
        'position'      => 'integer',
    ];

    public function facture(): BelongsTo
    {
        return $this->belongsTo(Facture::class);
    }
}
