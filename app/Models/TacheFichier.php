<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fichier joint à une tâche. Chiffré sur le disque PRIVÉ, il ne s'ouvre que par
 * l'application, pour les membres de l'agence (voir TacheFichierController).
 */
class TacheFichier extends Model
{
    use BelongsToAgency;

    protected $table = 'tache_fichiers';

    /** Au plus par tâche, et taille maximale d'un fichier (en kilo-octets). */
    public const MAX_PAR_TACHE = 10;
    public const TAILLE_MAX_KO = 10240;

    /** Formats acceptés : documents, tableaux, photos. */
    public const FORMATS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt'];

    protected $fillable = ['agency_id', 'tache_id', 'path', 'disk', 'original_name', 'mime_type', 'size', 'uploaded_by'];

    protected $hidden = ['path', 'disk', 'agency_id'];

    protected $casts = ['size' => 'integer', 'tache_id' => 'integer'];

    public function tache(): BelongsTo
    {
        return $this->belongsTo(Tache::class);
    }

    /** Ce que l'écran affiche. */
    public function presenter(): array
    {
        return ['id' => $this->id, 'nom' => $this->original_name, 'taille' => $this->size, 'type' => $this->mime_type];
    }
}
