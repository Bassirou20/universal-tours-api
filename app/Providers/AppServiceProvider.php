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
        // TVA à reverser des demandes de visa (celle des réservations suit ReservationDepenseObserver)
        \App\Models\DemandeVisa::observe(\App\Observers\DemandeVisaTvaObserver::class);

        // Mois clôturé : plus rien n'y change ses comptes
        foreach ([Reservation::class, \App\Models\DemandeVisa::class, \App\Models\Inscription::class, Paiement::class, \App\Models\Depense::class, \App\Models\Facture::class] as $modele) {
            foreach (['saving', 'deleting', 'restoring'] as $evenement) {
                if ($evenement !== 'restoring' || method_exists($modele, 'restoring')) {
                    $modele::{$evenement}([\App\Observers\ClotureObserver::class, $evenement]);
                }
            }
        }

        // Les ressources renvoient l'objet « à plat », sans clé d'enveloppe
        // "data" pour une ressource unique. Cela préserve le contrat de sortie
        // historique du frontend (ex. `api.post('/clients')` lit directement
        // l'objet) et évite une migration de tous les consommateurs JS.
        // NB : les collections paginées conservent leur forme paginator native
        // (on les retourne en transformant les items « in-place », pas via
        // Resource::collection, pour ne pas casser normalizePaged côté front).
        JsonResource::withoutWrapping();

        // Une connexion inutilisée depuis trop longtemps n'ouvre plus rien
        // et un compte désactivé non plus, même si sa connexion était encore ouverte
        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing(fn ($token, bool $valide) => $valide
            && (! $token->tokenable instanceof \App\Models\User || $token->tokenable->actif)
            && (! $token->last_used_at || $token->last_used_at->gte(now()->subDays((int) config('sanctum.inactivite_jours', 14)))));

        // Champs mal remplis : des messages en français, avec le nom du champ tel qu'à l'écran
        \Illuminate\Support\Facades\Validator::resolver(fn ($traduction, $donnees, $regles, $messages, $noms) => new \App\Support\ValidateurClair($traduction, $donnees, $regles, $messages, $noms));

        // Exports Excel : un nom saisi « =… » reste du texte
        config(['excel.value_binder.default' => \App\Support\ValeursExcel::class]);

        // En production, les liens générés (PDF, e-mails) sont toujours en https
        if ($this->app->isProduction()) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        // « Mot de passe oublié » : l'e-mail mène à la page du site (/reset-password),
        // en français et signé comme les autres e-mails de la plateforme
        \Illuminate\Auth\Notifications\ResetPassword::toMailUsing(function ($user, string $token) {
            $url = rtrim(config('app.frontend_url'), '/') . '/reset-password?' . http_build_query([
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ]);

            return (new \Illuminate\Notifications\Messages\MailMessage)
                ->subject('Choisir un nouveau mot de passe')
                ->markdown('emails.mot-de-passe-oublie', [
                    'prenom' => $user->prenom ?? null,
                    'url' => $url,
                    'minutes' => (int) config('auth.passwords.' . config('auth.defaults.passwords') . '.expire', 60),
                ]);
        });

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
