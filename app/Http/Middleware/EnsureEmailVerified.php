<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware « email vérifié » — impose la vérification de l'adresse email.
 *
 * Le modèle User du projet n'implémente PAS MustVerifyEmail (le middleware
 * stock `verified` de Laravel serait donc un no-op). On applique ici une règle
 * maison, calquée sur EnsureSubscriptionActive :
 *
 *   - L'app reste CONSULTABLE tant que l'email n'est pas vérifié (les GET
 *     passent) → le frontend peut afficher un bandeau « vérifiez votre email ».
 *   - Toute MUTATION (POST/PUT/PATCH/DELETE) est bloquée par un 403 portant le
 *     code `email_not_verified`.
 *   - Les endpoints « compte » indispensables restent accessibles (logout,
 *     changement de mdp, profil, renvoi du lien de vérification).
 *
 * Exemptions :
 *   - super_admin (compte plateforme, créé en seed)
 *   - requêtes non authentifiées (gérées en amont par auth:sanctum)
 *
 * Activation pilotée par config('auth.enforce_email_verification').
 *
 * À appliquer APRÈS auth:sanctum (a besoin de $request->user()).
 */
class EnsureEmailVerified
{
    /**
     * Routes (mutantes) toujours autorisées même email non vérifié.
     * Comparé via $request->is(...) — supporte les wildcards.
     *
     * @var array<int, string>
     */
    protected array $whitelist = [
        'api/logout',
        'api/password/change',
        'api/profile',
        'api/double-verification*',
        'api/me/sessions*',
        'api/me/photo',
        'api/email/resend-verification',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        // Fonctionnalité désactivable (ex. environnement de test).
        if (! config('auth.enforce_email_verification', true)) {
            return $next($request);
        }

        $user = $request->user();

        // Pas d'utilisateur (route publique mal configurée) → on laisse les
        // autres middlewares décider. Super_admin et emails déjà vérifiés
        // passent sans restriction.
        if (! $user || $user->isSuperAdmin() || $user->email_verified_at) {
            return $next($request);
        }

        // ─── À partir d'ici : email NON vérifié ──────────────────────────────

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

        // Mutation métier bloquée.
        return response()->json([
            'code'    => 'email_not_verified',
            'message' => "Rien ne peut être enregistré tant que votre adresse e-mail n'est pas confirmée. "
                . 'Cliquez sur le lien reçu par e-mail à votre inscription (regardez aussi dans les courriers indésirables).',
        ], 403);
    }
}
