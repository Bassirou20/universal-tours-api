<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Produit extends Model
{
    use HasFactory, LogsActivity, BelongsToAgency, GardeLeCreateur;

    // type: billet_avion, hotel, voiture, evenement
    protected $fillable = [
        'agency_id','type','nom','description','prix_base','devise','actif'
    ];

    protected $casts = [
        'actif' => 'boolean',
        'prix_base' => 'decimal:2'
    ];

    public function lignes()
    {
        return $this->hasMany(LigneReservation::class);
    }

    public function reservations()
    {
        return $this->hasMany(Reservation::class);
    }

    /** Forfaits rattachés (services de type événement). */
    public function forfaits()
    {
        return $this->hasMany(Forfait::class, 'event_id');
    }

     public function fournisseur()
    {
        return $this->belongsTo(Fournisseur::class);
    }
}
