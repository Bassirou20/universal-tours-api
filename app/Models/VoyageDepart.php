<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Une date d'un voyage, avec ses places et ses inscrits. */
class VoyageDepart extends Model
{
    use BelongsToAgency, LogsActivity, SoftDeletes;

    protected $table = 'voyage_departs';

    public const OUVERT = 'ouvert';
    public const FERME  = 'ferme';
    public const ANNULE = 'annule';

    protected $fillable = [
        'agency_id', 'voyage_id', 'date_depart', 'date_retour', 'rendez_vous', 'contact_sur_place', 'places', 'date_limite',
        'statut', 'prive', 'prix', 'plan_paiement', 'notes', 'annule_le', 'motif_annulation',
    ];

    protected $casts = [
        'date_depart' => 'date:Y-m-d',
        'date_retour' => 'date:Y-m-d',
        'date_limite' => 'date:Y-m-d',
        'places'      => 'integer',
        'prive'       => 'boolean',
        'prix'        => 'array',
        // [{pourcentage, quand: inscription|avant_depart, jours}] : voir App\Services\Echeancier
        'plan_paiement' => 'array',
        'annule_le'   => 'datetime',
    ];

    public function voyage(): BelongsTo
    {
        return $this->belongsTo(Voyage::class)->withTrashed();
    }

    public function inscriptions(): HasMany
    {
        return $this->hasMany(Inscription::class, 'depart_id');
    }

    public function depenses(): HasMany
    {
        return $this->hasMany(Depense::class, 'depart_id');
    }

    /** Ce qu'il faut réserver pour ce départ : voir App\Services\PrestationsDepart. */
    public function prestations(): HasMany
    {
        return $this->hasMany(DepartPrestation::class, 'depart_id');
    }

    protected static function booted(): void
    {
        // Départ supprimé (il n'a aucun inscrit) : ses coûts prévus et pas payés ne sont plus dus
        static::deleted(fn (VoyageDepart $d) => Depense::withoutGlobalScopes()->where('agency_id', $d->agency_id)->where('depart_id', $d->id)
            ->where('source', \App\Services\PrestationsDepart::SOURCE)->where('statut', 'en_attente')->get()->each->delete());
        static::deleted(fn (VoyageDepart $d) => \App\Services\TachesAuto::depart($d));
        // Départ déplacé ou annulé : les tâches automatiques suivent
        static::updated(function (VoyageDepart $d) {
            if ($d->wasChanged(['date_depart', 'date_retour', 'statut'])) {
                \App\Services\TachesAuto::depart($d);
            }
        });
    }

    /** Places occupées, recomptées dans la base (jamais un compteur stocké). */
    public function placesPrises(?int $saufInscription = null): int
    {
        return (int) Inscription::query()->where('depart_id', $this->id)->where('statut', Inscription::INSCRIT)
            ->when($saufInscription, fn ($q) => $q->whereKeyNot($saufInscription))
            ->lockForUpdate()->get(['id', 'nb_places'])->sum('nb_places');
    }

    /** Prix d'un tarif pour ce départ (prix propre au départ, sinon celui du voyage). */
    public function prixDe(VoyageTarif $tarif): float
    {
        $p = ((array) $this->prix)[(string) $tarif->id] ?? null;

        return round((float) ($p ?? $tarif->prix), 2);
    }

    public function estPasse(): bool
    {
        return $this->date_depart->lt(now()->startOfDay());
    }

    protected static function activityLabel($model): string
    {
        return trim(($model->voyage?->nom ?? '') . ' ' . $model->date_depart?->format('d/m/Y'));
    }
}
