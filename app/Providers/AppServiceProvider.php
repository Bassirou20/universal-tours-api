<?php

namespace App\Providers;

use App\Models\Reservation;
use App\Observers\ReservationObserver;
use App\Observers\PaiementObserver;
use App\Observers\ReservationDepenseObserver;
use App\Models\Paiement;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Reservation::observe(ReservationObserver::class);
        Paiement::observe(PaiementObserver::class);
        Reservation::observe(ReservationDepenseObserver::class);

        // Les ressources renvoient l'objet « à plat », sans clé d'enveloppe
        // "data" pour une ressource unique. Cela préserve le contrat de sortie
        // historique du frontend (ex. `api.post('/clients')` lit directement
        // l'objet) et évite une migration de tous les consommateurs JS.
        // NB : les collections paginées conservent leur forme paginator native
        // (on les retourne en transformant les items « in-place », pas via
        // Resource::collection, pour ne pas casser normalizePaged côté front).
        JsonResource::withoutWrapping();

        // Une connexion inutilisée depuis trop longtemps n'ouvre plus rien
        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing(fn ($token, bool $valide) => $valide
            && (! $token->last_used_at || $token->last_used_at->gte(now()->subDays((int) config('sanctum.inactivite_jours', 14)))));

        // En production, les liens générés (PDF, e-mails) sont toujours en https
        if ($this->app->isProduction()) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        // Politique de mot de passe par défaut (utilisée via Password::defaults()
        // dans les règles de validation, ex. à l'inscription). Min 8 caractères,
        // au moins une lettre ET un chiffre. On reste volontairement modéré pour
        // ne pas frustrer les utilisateurs, tout en éliminant les mots de passe
        // triviaux ("12345678"). En production, on refuse aussi les mots de passe
        // connus comme compromis (vérification HaveIBeenPwned, k-anonymity).
        Password::defaults(function () {
            $rule = Password::min(8)->letters()->numbers();

            return $this->app->isProduction()
                ? $rule->uncompromised()
                : $rule;
        });
    }
}
