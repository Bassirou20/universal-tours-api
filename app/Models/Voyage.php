<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Programme vendu par l'agence : excursion, circuit, séjour, Oumrah… */
class Voyage extends Model
{
    use BelongsToAgency, LogsActivity, SoftDeletes, GardeLeCreateur;

    protected $fillable = ['agency_id', 'categorie', 'nom', 'destination', 'duree', 'accroche', 'description', 'programme', 'inclus', 'conditions',
        'infos_pratiques', 'passeport_requis', 'actif', 'sur_mesure'];

    protected $hidden = ['legacy_produit_id'];

    protected $casts = ['actif' => 'boolean', 'sur_mesure' => 'boolean', 'passeport_requis' => 'boolean', 'programme' => 'array'];

    /** Pèlerinages : le passeport est demandé sans que l'agence ait à le cocher. */
    public static function demandePasseport(?string $categorie): bool
    {
        return in_array(mb_strtolower(trim((string) $categorie)), ['oumrah', 'omra', 'oumra', 'hajj'], true);
    }

    public function tarifs(): HasMany
    {
        return $this->hasMany(VoyageTarif::class)->orderBy('position')->orderBy('id');
    }

    /** Les plus récentes d'abord. */
    public function affiches(): HasMany
    {
        return $this->hasMany(VoyageAffiche::class)->orderByDesc('id');
    }

    public function departs(): HasMany
    {
        return $this->hasMany(VoyageDepart::class)->orderBy('date_depart');
    }
}
