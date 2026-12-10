<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ligne de coût fournisseur d'une cotation.
 *  - type « variable » : coût PAR VOYAGEUR (hébergement, repas, entrées…)
 *  - type « fixe »     : coût POUR LE GROUPE (bus, guide…), réparti sur les payants
 */
class CotationLigne extends Model
{
    use BelongsToAgency;

    public const CATEGORIES = [
        'Transport', 'Transfert', 'Hébergement', 'Repas', 'Excursion',
        'Guide', 'Logistique', 'Visa', 'Assurance', 'Autre',
    ];
    public const TYPES   = ['fixe', 'variable'];
    public const STATUTS = ['a_negocier', 'a_confirmer', 'confirme'];

    protected $fillable = [
        'agency_id', 'cotation_id', 'position', 'categorie', 'prestation', 'fournisseur',
        'unite', 'quantite', 'cout_unitaire', 'type', 'statut', 'note',
    ];

    protected $casts = [
        'position'      => 'integer',
        'quantite'      => 'float',
        'cout_unitaire' => 'float',
    ];

    public function cotation(): BelongsTo
    {
        return $this->belongsTo(Cotation::class);
    }
}
