<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VoyageTarif extends Model
{
    use BelongsToAgency, LogsActivity;

    protected $fillable = ['agency_id', 'voyage_id', 'libelle', 'prix', 'personnes', 'position', 'actif'];

    protected $hidden = ['legacy_forfait_id'];

    protected $casts = ['prix' => 'float', 'personnes' => 'integer', 'position' => 'integer', 'actif' => 'boolean'];

    public function voyage(): BelongsTo
    {
        return $this->belongsTo(Voyage::class);
    }
}
