<?php

namespace App\Http\Middleware;

use App\Models\Agency;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware "abonnement actif" — applique l'expiration de l'essai gratuit.
 *
 * Stratégie « lecture seule » :
 *  - L'app reste CONSULTABLE quand l'essai est expiré (les GET passent),
 *    pour que le frontend puisse afficher un bandeau + ses données.
 *  - Toute MUTATION (POST/PUT/PATCH/DELETE) est bloquée par un 403 portant
 *    le code `trial_expired`, que le frontend intercepte pour rediriger
 *    vers la page d'abonnement / d'upgrade.
 *
 * Exceptions (toujours autorisées, même essai expiré) :
 *  - super_admin (et toute requête sans tenant)
 *  - méthodes idempotentes GET/HEAD/OPTIONS
 *  - endpoints « compte » indispensables (logout, changement de mdp,
 *    renvoi d'email de vérification)
 *
 * À appliquer APRÈS le middleware `tenant` (a besoin de current_agency()).
 */
class EnsureSubscriptionActive
{
    /**
     * Routes (mutantes) toujours autorisées même si l'essai est expiré.
     * Comparé via $request->is(...) — supporte les wildcards.
     *
     * @var array<int, string>
     */
    protected array $whitelist = [
        'api/logout',
        'api/password/change',
        'api/email/resend-verification',
        'api/profile',
        'api/double-verification*',
        'api/me/sessions*',
        // Souscription / paiement : doit rester possible quand l'essai est expiré.
        'api/billing/*',
        // Répondre au support : surtout utile quand l'abonnement pose problème.
        'api/agency/acces-support*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $agency = current_agency();

        // Pas de tenant (super_admin en vue cross-agences) → on laisse passer.
        if (! $agency instanceof Agency) {
            return $next($request);
        }

        // Super_admin (même en mode impersonate) n'est jamais bloqué.
        if (Tenant::isSuperAdmin()) {
            return $next($request);
        }

        // Deux causes de blocage possibles :
        //  - essai gratuit expiré (trial)
        //  - abonnement payant échu au-delà de la grâce (filet indépendant du
        //    cron `subscriptions:scan`, qui pourrait ne pas tourner en prod).
        $trialExpired = $agency->isTrialExpired();
        $paidExpired  = $agency->isPaidAccessExpired();

        // Tout est en règle → rien à faire.
        if (! $trialExpired && ! $paidExpired) {
            return $next($request);
        }

        // ─── À partir d'ici : l'accès est échu ───────────────────────────────

        // Lecture autorisée (consultation en mode read-only).
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        // Endpoints « compte » indispensables → autorisés.
        foreach ($this->whitelist as $pattern) {
            if ($request->is($pattern)) {
                return $next($request);
            }
        }

        // Mutation métier bloquée. On distingue l'essai (trial_expired) de
        // l'abonnement payant échu (subscription_expired) pour que le frontend
        // affiche le bon message / la bonne action.
        if ($trialExpired) {
            return response()->json([
                'code'          => 'trial_expired',
                'message'       => "Votre essai gratuit est terminé : vous pouvez consulter vos données, mais plus rien enregistrer. "
                    . 'Choisissez une formule pour continuer.',
                'status'        => $agency->status,
                'trial_ends_at' => optional($agency->trial_ends_at)->toIso8601String(),
            ], 403);
        }

        return response()->json([
            'code'            => 'subscription_expired',
            'message'         => "Votre abonnement n'est plus payé : vous pouvez consulter vos données, mais plus rien enregistrer. "
                . 'Renouvelez-le pour continuer.',
            'status'          => $agency->status,
            'next_billing_at' => optional($agency->next_billing_at)->toIso8601String(),
        ], 403);
    }
}
