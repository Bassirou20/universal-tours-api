<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** Affiche d'un voyage (ou d'un de ses départs), stockée sur le disque privé. */
class VoyageAffiche extends Model
{
    use BelongsToAgency, LogsActivity;

    public const DISK = 'local';
    public const MAX_PAR_VOYAGE = 10;

    protected $table = 'voyage_affiches';

    protected $fillable = ['agency_id', 'voyage_id', 'depart_id', 'path', 'apercu_path', 'nom', 'taille', 'largeur', 'hauteur', 'created_by'];

    protected $hidden = ['path', 'apercu_path', 'agency_id', 'created_by'];

    protected static function booted(): void
    {
        static::deleted(fn (self $a) => Storage::disk(self::DISK)->delete([$a->path, $a->apercu_path]));
    }

    public function voyage(): BelongsTo
    {
        return $this->belongsTo(Voyage::class);
    }
}
