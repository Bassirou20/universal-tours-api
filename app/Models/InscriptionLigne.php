<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;

/** Tarif choisi, copié et figé au moment de l'inscription. */
class InscriptionLigne extends Model
{
    use BelongsToAgency;

    protected $table = 'inscription_lignes';

    protected $fillable = ['agency_id', 'inscription_id', 'tarif_id', 'libelle', 'prix_unitaire', 'personnes', 'quantite'];

    protected $casts = ['prix_unitaire' => 'float', 'personnes' => 'integer', 'quantite' => 'integer'];
}
