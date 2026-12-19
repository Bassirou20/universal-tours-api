<?php

namespace App\Http\Middleware;

use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gating « accès selon la formule » (plan).
 *
 * Bloque une route si la formule de l'agence courante ne débloque pas le module
 * premium demandé. Usage dans routes/api.php :
 *
 *   Route::apiResource('fournisseurs', ...)->middleware('plan:suppliers_expenses');
 *
 * Règles :
 *  - super_admin            → jamais bloqué (support / vue plateforme) ;
 *  - aucune agence courante → laissé passer (contexte cross-agence) ;
 *  - module présent dans la formule → passe ;
 *  - sinon → 403 { code: 'feature_not_in_plan', feature, plan }.
 *
 * Doit s'exécuter APRÈS SetTenantContext (a besoin de current_agency()).
 * L'ordre est garanti par $middlewarePriority dans le Kernel.
 */
class EnsurePlanFeature
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        // Le super_admin n'est jamais limité par une formule.
        if (Tenant::isSuperAdmin()) {
            return $next($request);
        }

        $agency = current_agency();

        // Pas de tenant résolu (ne devrait pas arriver derrière auth+tenant) :
        // on laisse passer, les autres garde-fous (role:, scope) restent actifs.
        if (! $agency) {
            return $next($request);
        }

        if ($agency->hasModule($feature)) {
            return $next($request);
        }

        return response()->json([
            'code'    => 'feature_not_in_plan',
            'feature' => $feature,
            'plan'    => $agency->plan,
            'message' => "Cette fonction n'est pas dans votre formule " . \App\Services\SubscriptionService::nom($agency->plan) . '. '
                . 'Passez à une formule supérieure pour vous en servir.',
        ], 403);
    }
}
