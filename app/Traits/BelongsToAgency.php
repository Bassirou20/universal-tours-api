<?php

namespace App\Traits;

use App\Models\Agency;
use App\Scopes\AgencyScope;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trait à appliquer sur tous les modèles ayant une colonne `agency_id`.
 *
 * Effets automatiques :
 *  1. Global Scope : toute requête Eloquent (`Model::query()`, `find()`, etc.)
 *     est automatiquement filtrée par `agency_id = tenant_id()`.
 *
 *  2. Auto-injection : à la création (`Model::create()`, `->save()`), si
 *     `agency_id` n'est pas défini, il est automatiquement assigné au
 *     tenant courant.
 *
 *  3. Relation : ajoute la méthode `agency()` pour accéder à l'agence parent.
 *
 * ATTENTION — Le scope NE protège PAS contre :
 *  - Les règles `exists:table,id` de validation (requêtes brutes Laravel)
 *  - Les `DB::table()` ou `DB::raw()` (bypass complet d'Eloquent)
 *  - Les `firstOrCreate()` sans inclure agency_id dans le WHERE
 *  Ces cas doivent être corrigés manuellement (cf Steps 6 et 8).
 */
trait BelongsToAgency
{
    /**
     * Boot du trait — exécuté au moment où le modèle est résolu.
     */
    protected static function bootBelongsToAgency(): void
    {
        // 1. Global Scope : ajoute WHERE agency_id = X à toutes les requêtes
        static::addGlobalScope(new AgencyScope());

        // 2. Auto-injection : à la création, fixer agency_id si absent
        static::creating(function ($model) {
            if (empty($model->agency_id) && Tenant::has()) {
                $model->agency_id = Tenant::id();
            }
        });
    }

    /**
     * Relation vers l'agence propriétaire.
     */
    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }
}
