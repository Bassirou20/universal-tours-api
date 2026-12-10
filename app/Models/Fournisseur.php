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

    public function produits()
    {
        return $this->hasMany(Produit::class);
    }
}
