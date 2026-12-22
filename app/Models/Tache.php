<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Une chose à faire : écrite par un membre, ou créée automatiquement (voir App\Services\TachesAuto).
 * Sans personne désignée, elle est à toute l'équipe.
 */
class Tache extends Model
{
    use BelongsToAgency, GardeLeCreateur, SoftDeletes;

    protected $table = 'taches';

    /** Ce qu'une tâche peut concerner : modèle et page. */
    public const SUJETS = [
        'cotation'    => [Cotation::class, '/devis/'],
        'depart'      => [VoyageDepart::class, '/departs/'],
        'inscription' => [Inscription::class, '/inscriptions/'],
        'reservation' => [Reservation::class, '/reservations/'],
        'visa'        => [DemandeVisa::class, '/visas/'],
        'dossier'     => [Dossier::class, '/dossiers/'],
    ];

    protected $fillable = ['agency_id', 'titre', 'note', 'echeance', 'heure', 'assigne_a', 'client_id', 'sujet_type', 'sujet_id'];

    protected $casts = ['echeance' => 'date:Y-m-d', 'fait_le' => 'datetime', 'rappel_heure_le' => 'datetime', 'assigne_a' => 'integer', 'client_id' => 'integer', 'sujet_id' => 'integer'];

    /** « 14:30 », ou null sans heure. */
    public function heureCourte(): ?string
    {
        return $this->heure ? substr((string) $this->heure, 0, 5) : null;
    }

    /** « 14 h 30 », « 9 h » : l'heure telle qu'on l'écrit. */
    public static function heureFr(?string $heure): ?string
    {
        if (! $heure) {
            return null;
        }
        [$h, $m] = array_map('intval', explode(':', $heure) + [1 => 0]);

        return $h . ' h' . ($m > 0 ? ' ' . str_pad((string) $m, 2, '0', STR_PAD_LEFT) : '');
    }

    /** Le moment où la tâche est attendue (jour et heure), ou null. */
    public function moment(): ?\Illuminate\Support\Carbon
    {
        return $this->echeance && $this->heure ? $this->echeance->copy()->setTimeFromTimeString((string) $this->heure) : null;
    }

    public function assigne(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigne_a');
    }

    public function auteurFait(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fait_par');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function scopeAFaire(Builder $q): Builder
    {
        return $q->whereNull($this->qualifyColumn('fait_le'));
    }

    /** Les tâches d'un membre : les siennes et celles de toute l'équipe. */
    public function scopeDe(Builder $q, int $userId): Builder
    {
        return $q->where(fn ($w) => $w->where('assigne_a', $userId)->orWhereNull('assigne_a'));
    }
}
