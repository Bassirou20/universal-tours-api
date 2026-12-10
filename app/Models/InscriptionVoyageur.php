<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;

class InscriptionVoyageur extends Model
{
    use BelongsToAgency;

    protected $table = 'inscription_voyageurs';

    protected $fillable = ['agency_id', 'inscription_id', 'position', 'nom', 'prenom', 'telephone', 'date_naissance', 'passeport_numero', 'remarques'];

    protected $casts = ['date_naissance' => 'date:Y-m-d'];
}
