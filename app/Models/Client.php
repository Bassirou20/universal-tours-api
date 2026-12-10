<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Client extends Model
{
    use HasFactory, SoftDeletes, LogsActivity, BelongsToAgency, GardeLeCreateur;

    protected $fillable = [
        'agency_id',
        'nom', 'prenom', 'email', 'telephone', 'adresse', 'pays', 'notes',
        'date_naissance', 'passeport_numero', 'passeport_expiration',
    ];

    protected $casts = ['date_naissance' => 'date:Y-m-d', 'passeport_expiration' => 'date:Y-m-d'];

    public function reservations()
    {
        return $this->hasMany(Reservation::class);
    }
}
