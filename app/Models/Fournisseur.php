<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Fournisseur extends Model
{
    use HasFactory, BelongsToAgency, LogsActivity, GardeLeCreateur;

    // `guarded = ['id']` permet agency_id en mass-assignment.
    // L'auto-injection via le trait BelongsToAgency le pose automatiquement.
    protected $guarded = ['id'];

    /** Types de fournisseur, dans l'ordre des listes. */
    public const TYPES = [
        'billets'    => "Billets d'avion",
        'assurances' => 'Assurances',
        'hotels'     => 'Hôtels',
        'voitures'   => 'Location de voitures',
        'visas'      => 'Visas',
        'impots'     => 'Impôts et taxes',
        'autre'      => 'Autre',
    ];

    /** Type de fournisseur qui sert un type de vente (billet → billets…). */
    public const TYPE_DES_VENTES = [
        Reservation::TYPE_BILLET_AVION => 'billets',
        Reservation::TYPE_ASSURANCE    => 'assurances',
        Reservation::TYPE_HOTEL        => 'hotels',
        Reservation::TYPE_VOITURE      => 'voitures',
        Reservation::TYPE_EVISA        => 'visas',
    ];

    public static function typePourVente(?string $typeVente): ?string
    {
        return self::TYPE_DES_VENTES[$typeVente] ?? null;
    }

    public function produits()
    {
        return $this->hasMany(Produit::class);
    }
}
