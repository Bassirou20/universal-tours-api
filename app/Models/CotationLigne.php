<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ligne de coût fournisseur d'une cotation (voir App\Services\CotationCalculator).
 *  - type « variable » : coût PAR VOYAGEUR (entrées, repas, vols…) ;
 *  - type « chambre »  : coût PAR CHAMBRE de « capacite » personnes, partagé entre elles ;
 *  - type « vehicule » : coût PAR VÉHICULE de « capacite » places (vide = un seul véhicule) ;
 *  - type « fixe »     : coût POUR LE GROUPE (guide, frais de site…).
 * Le coût est multiplié par la quantité, dans son unité (nuits, jours, repas…).
 * Une ligne en EUR est convertie au taux de la cotation (655,957 par défaut).
 * « formule » vide : la ligne vaut pour toutes les formules de la cotation.
 */
class CotationLigne extends Model
{
    use BelongsToAgency;

    public const CATEGORIES = [
        'Transport', 'Transfert', 'Hébergement', 'Repas', 'Excursion',
        'Guide', 'Logistique', 'Visa', 'Assurance', 'Autre',
    ];
    public const TYPES   = ['variable', 'chambre', 'vehicule', 'fixe'];
    /** Unité de la quantité ; vide = « fois ». */
    public const UNITES  = ['nuit', 'jour', 'repas', 'trajet', 'heure'];
    public const DEVISES = ['XOF', 'EUR'];
    public const STATUTS = ['a_negocier', 'a_confirmer', 'confirme'];

    protected $fillable = [
        'agency_id', 'cotation_id', 'position', 'categorie', 'prestation', 'fournisseur',
        'unite', 'quantite', 'cout_unitaire', 'devise', 'type', 'capacite', 'cout_enfant', 'cout_individuelle',
        'formule', 'statut', 'note',
    ];

    protected $casts = [
        'position'      => 'integer',
        'quantite'      => 'float',
        'cout_unitaire' => 'float',
        'capacite'      => 'integer',
        'cout_enfant'       => 'float',
        'cout_individuelle' => 'float',
    ];

    public function cotation(): BelongsTo
    {
        return $this->belongsTo(Cotation::class);
    }
}
