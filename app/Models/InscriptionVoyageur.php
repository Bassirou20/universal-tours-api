<?php

namespace App\Models;

use App\Casts\Confidentiel;
use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;

class InscriptionVoyageur extends Model
{
    use BelongsToAgency;

    protected $table = 'inscription_voyageurs';

    protected $fillable = ['agency_id', 'inscription_id', 'position', 'nom', 'prenom', 'telephone', 'date_naissance', 'nationalite', 'passeport_numero', 'passeport_expiration', 'remarques'];

    protected $hidden = ['passeport_index'];

    protected $casts = ['passeport_numero' => Confidentiel::class, 'date_naissance' => 'date:Y-m-d', 'passeport_expiration' => 'date:Y-m-d'];
}
