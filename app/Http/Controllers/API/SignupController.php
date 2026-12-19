<?php

namespace App\Http\Controllers\API;

use App\Exceptions\GoogleIdentiteInvalide;
use App\Http\Controllers\Controller;
use App\Mail\NewSubscriberMail;
use App\Mail\WelcomeAgencyMail;
use App\Models\Agency;
use App\Models\User;
use App\Services\Connexions;
use App\Services\GoogleIdentite;
use App\Services\NotificationService;
use App\Services\SignupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Inscription publique d'une nouvelle agence (auto-signup).
 *
 * Toutes ces routes sont PUBLIQUES (pas de auth requise).
 * Protégées par rate-limiting (config dans RouteServiceProvider ou routes/api.php).
 */
class SignupController extends Controller
{
    public function __construct(
        private readonly SignupService $service
    ) {}

    /**
     * POST /api/signup
     * Crée une agence + son owner + essai gratuit (config billing.trial_days) + login automatique.
     */
    public function signup(Request $request)
    {
        // ── Honeypot anti-bot ──────────────────────────────────────────────
        // Le champ `website` est masqué côté client (hors écran, aria-hidden,
        // tabindex -1) : un humain ne le remplit jamais, mais la plupart des
        // bots remplissent tous les champs du formulaire. S'il est rempli, on
        // rejette silencieusement (message générique, aucune création).
        if (filled($request->input('website'))) {
            Log::warning('Signup honeypot déclenché', ['ip' => $request->ip()]);
            return response()->json(['message' => 'Requête invalide.'], 422);
        }

        $data = $request->validate([
            // Agence
            'agency_name'    => 'required|string|min:2|max:255',
            'ref_prefix'     => ['nullable', 'string', 'size:3', 'alpha', Rule::unique('agencies', 'ref_prefix')],
            'phone'          => ['nullable', 'string', 'max:50', \App\Support\Saisie::TELEPHONE],
            'address'        => 'nullable|string|max:1000',

            // Owner
            'owner_email'    => ['required', \App\Support\Saisie::EMAIL, 'max:255', 'unique:users,email'],
            'owner_prenom'   => 'required|string|max:100',
            'owner_nom'      => 'required|string|max:100',
            'owner_password' => ['required', 'confirmed', Password::defaults()],

            // CGU
            'terms_accepted' => 'required|accepted',
        ], [
            'ref_prefix.unique'      => 'Ce préfixe est déjà utilisé. Laissez vide pour qu\'on le génère automatiquement.',
            'ref_prefix.size'        => 'Le préfixe doit faire exactement 3 lettres.',
            'ref_prefix.alpha'       => 'Le préfixe ne doit contenir que des lettres.',
            'owner_email.unique'     => 'Cet email est déjà associé à un compte existant.',
            'owner_password.confirmed' => 'Les mots de passe ne correspondent pas.',
            'terms_accepted.accepted'  => 'Vous devez accepter les conditions d\'utilisation.',
        ] + \App\Support\MotDePasse::MESSAGES);

        return $this->creer($data);
    }

    /**
     * POST /api/signup/google
     * Même création d'agence, mais le compte propriétaire vient de Google :
     * email confirmé par Google, pas de mot de passe à choisir (il pourra en
     * définir un plus tard avec « Mot de passe oublié »).
     */
    public function signupGoogle(Request $request, GoogleIdentite $google)
    {
        if (filled($request->input('website'))) {
            Log::warning('Signup honeypot déclenché', ['ip' => $request->ip()]);
            return response()->json(['message' => 'Requête invalide.'], 422);
        }

        $data = $request->validate([
            'credential'     => 'required|string|max:4096',
            'agency_name'    => 'required|string|min:2|max:255',
            'ref_prefix'     => ['nullable', 'string', 'size:3', 'alpha', Rule::unique('agencies', 'ref_prefix')],
            'phone'          => ['nullable', 'string', 'max:50', \App\Support\Saisie::TELEPHONE],
            'address'        => 'nullable|string|max:1000',
            'owner_prenom'   => 'nullable|string|max:100',
            'owner_nom'      => 'nullable|string|max:100',
            'terms_accepted' => 'required|accepted',
        ], [
            'ref_prefix.unique'       => 'Ce préfixe est déjà utilisé. Laissez vide pour qu\'on le génère automatiquement.',
            'ref_prefix.size'         => 'Le préfixe doit faire exactement 3 lettres.',
            'ref_prefix.alpha'        => 'Le préfixe ne doit contenir que des lettres.',
            'terms_accepted.accepted' => 'Vous devez accepter les conditions d\'utilisation.',
        ]);

        if (! GoogleIdentite::configuree()) {
            return response()->json(['message' => "L'inscription avec Google n'est pas activée."], 503);
        }

        try {
            $id = $google->verifier($data['credential']);
        } catch (GoogleIdentiteInvalide $e) {
            return response()->json(['message' => $e->getMessage()], 401);
        }

        $existe = User::where('google_id', $id['sub'])->exists()
            || User::whereRaw('lower(email) = ?', [Str::lower($id['email'])])->exists();
        if ($existe) {
            return response()->json([
                'message'         => "Un compte existe déjà avec l'adresse {$id['email']}. Connectez-vous avec Google.",
                'compte_existant' => true,
            ], 409);
        }

        // Prénom et nom : ceux saisis, sinon ceux du compte Google
        $prenom = trim((string) ($data['owner_prenom'] ?? '')) ?: $id['prenom'];
        $nom = trim((string) ($data['owner_nom'] ?? '')) ?: $id['nom'];
        $manquants = array_filter([
            'owner_prenom' => $prenom === '' ? ['Indiquez votre prénom.'] : null,
            'owner_nom'    => $nom === '' ? ['Indiquez votre nom.'] : null,
        ]);
        if ($manquants) {
            return response()->json(['message' => 'Indiquez votre prénom et votre nom.', 'errors' => $manquants], 422);
        }

        return $this->creer([
            'agency_name'    => $data['agency_name'],
            'ref_prefix'     => $data['ref_prefix'] ?? null,
            'phone'          => $data['phone'] ?? null,
            'address'        => $data['address'] ?? null,
            'owner_email'    => $id['email'],
            'owner_prenom'   => $prenom,
            'owner_nom'      => $nom,
            // Mot de passe inconnu de tous : la connexion se fait avec Google
            'owner_password' => Str::password(40),
            'google_id'      => $id['sub'],
        ]);
    }

    /** Crée l'agence, prévient la plateforme et ouvre la session (inscription classique ou Google). */
    private function creer(array $data)
    {
        try {
            // 1. Créer l'agence + owner + données démo en une transaction
            $result = $this->service->signup($data);

            $user    = $result['user'];
            $agency  = $result['agency'];
            $token   = $result['verification_token'];

            // 2. Envoyer l'email de bienvenue (best effort — on ne bloque pas si l'email échoue)
            // Après la réponse : l'inscription ne dépend pas de la vitesse de la messagerie
            defer(function () use ($user, $agency, $token) {
                try {
                    Mail::to($user->email)->send(new WelcomeAgencyMail($agency, $user, $token));
                } catch (\Throwable $e) {
                    Log::warning('WelcomeAgencyMail failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
                }
            });

            // 2bis. Alerter la plateforme (super_admins) : in-app + email.
            //       Best effort — n'interrompt jamais l'inscription.
            $this->alertPlatformNewSubscriber($agency, $user);

            // 3. Connexion ouverte aussitôt, comme après un mot de passe
            return Connexions::ouvrir(request(), $user, [
                'message' => 'Votre agence a été créée avec succès !',
                'agency'  => $agency,
                'user'    => $user,
            ], 'inscription', 201);

        } catch (\Throwable $e) {
            Log::error('Signup failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return response()->json([
                'message' => 'Erreur lors de la création de votre agence. Merci de réessayer.',
                'error'   => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Alerte les super_admins (et l'email plateforme optionnel) d'un nouvel
     * abonné. Tout est best-effort : aucune erreur ne remonte au signup.
     */
    private function alertPlatformNewSubscriber(Agency $agency, User $owner): void
    {
        // 1. Notification in-app (cloche super-admin)
        try {
            NotificationService::notifySuperAdmins(
                type: 'new_subscriber',
                title: 'Nouvelle agence : ' . $agency->name,
                body: $owner->prenom . ' ' . $owner->nom . ' (' . $owner->email . ') vient de s\'inscrire.',
                url: '/super-admin/agencies',
                data: ['agency_id' => $agency->id, 'plan' => $agency->plan],
            );
        } catch (\Throwable $e) {
            Log::warning('notifySuperAdmins (new_subscriber) failed', ['error' => $e->getMessage()]);
        }

        // 2. Email aux super_admins + adresse plateforme configurée (optionnelle)
        try {
            $recipients = User::where('role', User::ROLE_SUPER_ADMIN)
                ->pluck('email')
                ->filter()
                ->all();

            $platformEmail = config('services.platform.alert_email');
            if ($platformEmail) {
                $recipients[] = $platformEmail;
            }

            $recipients = array_values(array_unique($recipients));

            if (! empty($recipients)) {
                defer(function () use ($recipients, $agency, $owner) {
                    try {
                        Mail::to($recipients)->send(new NewSubscriberMail($agency, $owner));
                    } catch (\Throwable $e) {
                        Log::warning('NewSubscriberMail failed', ['agency_id' => $agency->id, 'error' => $e->getMessage()]);
                    }
                });
            }
        } catch (\Throwable $e) {
            Log::warning('NewSubscriberMail failed', ['agency_id' => $agency->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * GET /api/verify-email/{token}
     * Valide le token de vérification d'email.
     */
    public function verifyEmail(string $token)
    {
        $user = $this->service->verifyEmail($token);

        if (! $user) {
            return response()->json([
                'message' => 'Lien de vérification invalide ou expiré.',
                'verified' => false,
            ], 404);
        }

        return response()->json([
            'message' => 'Email vérifié avec succès !',
            'verified' => true,
            'user'    => $user,
        ]);
    }

    /**
     * POST /api/signup/check-email
     * Vérifie si un email est disponible (helper temps réel).
     */
    public function checkEmail(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        return response()->json([
            'available' => $this->service->isEmailAvailable($request->get('email')),
        ]);
    }

    /**
     * POST /api/signup/check-prefix
     * Vérifie si un préfixe est disponible (helper temps réel).
     */
    public function checkPrefix(Request $request)
    {
        $request->validate([
            'prefix' => 'required|string|size:3|alpha',
        ]);

        return response()->json([
            'available' => $this->service->isPrefixAvailable($request->get('prefix')),
        ]);
    }
}
