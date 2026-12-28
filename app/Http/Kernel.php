<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        // Le travail « après la réponse » (e-mails de bienvenue, alertes) part une fois la page servie
        \Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks::class,
        // Une adresse inventée dans l'en-tête Host se retrouverait dans les liens envoyés aux clients
        \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\TrustProxies::class,
        \App\Http\Middleware\EntetesSecurite::class,
        \Illuminate\Http\Middleware\HandleCors::class,
        \App\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
    ];

    /**
     * The priority-sorted list of middleware.
     *
     * Force le middleware `tenant` (SetTenantContext) à s'exécuter AVANT
     * SubstituteBindings (route-model binding). Sans cela, Laravel résout les
     * modèles type-hintés (ex. `show(Client $client)`) AVANT que l'agence
     * courante ne soit définie → le Global Scope d'agence n'est pas appliqué
     * → faille IDOR cross-tenant. L'ordre garanti ici est :
     *   auth → tenant → SubstituteBindings → subscription → role → controller.
     *
     * @var array<int, class-string>
     */
    protected $middlewarePriority = [
        \App\Http\Middleware\LireCookieConnexion::class,
        \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
        \Illuminate\Routing\Middleware\ThrottleRequests::class,
        \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class,
        \Illuminate\Contracts\Session\Middleware\AuthenticatesSessions::class,
        // ⬇️ tenant AVANT le binding : sécurise le route-model binding multi-tenant.
        \App\Http\Middleware\SetTenantContext::class,
        \App\Http\Middleware\MotDePasseProvisoire::class,
        \Illuminate\Routing\Middleware\SubstituteBindings::class,
        \App\Http\Middleware\EnsureSubscriptionActive::class,
        \App\Http\Middleware\EnsureEmailVerified::class,
        // Gating par formule (modules premium) — après tenant, avant role.
        \App\Http\Middleware\EnsurePlanFeature::class,
        \App\Http\Middleware\RoleMiddleware::class,
        \Illuminate\Auth\Middleware\Authorize::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        'web' => [
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],

        'api' => [
            // \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            // Le cookie de connexion devient un jeton avant toute reconnaissance de la personne
            \App\Http\Middleware\LireCookieConnexion::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class.':api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],
    ];

    /**
     * The application's middleware aliases.
     *
     * Aliases may be used instead of class names to conveniently assign middleware to routes and groups.
     *
     * @var array<string, class-string|string>
     */
    protected $middlewareAliases = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'auth.session' => \Illuminate\Session\Middleware\AuthenticateSession::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'precognitive' => \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
        'signed' => \App\Http\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'lien.suivi' => \App\Http\Middleware\ResoudreLienSuivi::class,
        'lien.proposition' => \App\Http\Middleware\ResoudreLienProposition::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,


         'role' => \App\Http\Middleware\RoleMiddleware::class,
         // Profil Comptable : l'argent de l'agence ; le reste en lecture
         'profil.comptable' => \App\Http\Middleware\ProfilComptable::class,

         // Multi-tenancy : définit l'agence courante après auth:sanctum
         'tenant' => \App\Http\Middleware\SetTenantContext::class,

         // Mot de passe provisoire : à remplacer avant d'ouvrir les données
         'mdp.definitif' => \App\Http\Middleware\MotDePasseProvisoire::class,

         // Exports : qui a téléchargé quelle liste
         'journal' => \App\Http\Middleware\Journaliser::class,

         // Abonnement : bloque les mutations quand l'essai gratuit est expiré
         'subscription' => \App\Http\Middleware\EnsureSubscriptionActive::class,

         // Email vérifié : bloque les mutations tant que l'email n'est pas confirmé
         'verified.email' => \App\Http\Middleware\EnsureEmailVerified::class,

         // Formule : bloque l'accès aux modules premium hors formule
         'plan' => \App\Http\Middleware\EnsurePlanFeature::class,
    ];
}
