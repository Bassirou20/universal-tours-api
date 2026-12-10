<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Participant extends Model
{
    use HasFactory, SoftDeletes, BelongsToAgency;

     protected $fillable = [
        'agency_id',
        'nom',
        'prenom',
        'age',
        'passeport',
        'remarques',
        'role',
        'produit_id',
        'reservation_id',
    ];

     public function produit()
    {
        return $this->belongsTo(Produit::class);
    }

    public function reservation()
    {
        return $this->belongsTo(Reservation::class);
    }
}
