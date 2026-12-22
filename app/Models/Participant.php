<?php

namespace App\Models;

use App\Casts\Confidentiel;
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
        'pnr',
        'produit_id',
        'reservation_id',
    ];

    protected $hidden = ['passeport_index'];

    protected $casts = ['passeport' => Confidentiel::class];

     public function produit()
    {
        return $this->belongsTo(Produit::class);
    }

    public function reservation()
    {
        return $this->belongsTo(Reservation::class);
    }
}
