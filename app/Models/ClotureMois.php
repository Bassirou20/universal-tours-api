<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un mois clôturé d'une agence, puis rouvert s'il l'a été. Ses règles sont dans App\Services\Clotures. */
class ClotureMois extends Model
{
    use BelongsToAgency;

    protected $table = 'clotures_mois';

    protected $fillable = ['agency_id', 'mois', 'actif', 'chiffres', 'cloture_par', 'cloture_le', 'rouvert_par', 'rouvert_le', 'motif_reouverture'];

    protected $casts = ['actif' => 'boolean', 'chiffres' => 'array', 'cloture_le' => 'datetime', 'rouvert_le' => 'datetime'];

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cloture_par')->withoutGlobalScopes();
    }

    public function auteurReouverture(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rouvert_par')->withoutGlobalScopes();
    }
}
