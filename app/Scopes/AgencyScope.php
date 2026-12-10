<?php

namespace App\Scopes;

use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Global Scope multi-tenancy.
 *
 * Ajoute automatiquement WHERE agency_id = <tenant courant> sur toutes
 * les requêtes Eloquent des modèles utilisant le trait BelongsToAgency.
 *
 * Comportement :
 *  - Tenant défini (user normal authentifié) → filtre sur agency_id
 *  - Tenant NULL (super_admin sans agence sélectionnée, ou contexte CLI) → AUCUN filtre
 *    Dans ce cas, le super_admin voit tout, et les commands cron doivent
 *    explicitement boucler par agence (cf Step 9).
 *
 * Bypass possibles (pour cas légitimes) :
 *  - Model::withoutGlobalScope(AgencyScope::class)->get()
 *  - Model::withoutGlobalScopes()->get()
 */
class AgencyScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenantId = Tenant::id();

        // Pas de tenant courant → on n'ajoute pas de filtre.
        // Cela permet au super_admin de voir toutes les agences, et aux
        // commands CLI de tourner (elles devront scoper manuellement).
        if ($tenantId === null) {
            return;
        }

        $builder->where($model->getTable() . '.agency_id', $tenantId);
    }
}
