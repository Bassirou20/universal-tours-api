<?php

namespace App\Http\Controllers\API;

use App\Exceptions\GoogleIdentiteInvalide;
use App\Http\Controllers\Controller;
use App\Mail\AlerteSecuriteMail;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Connexions;
use App\Services\DoubleVerification;
use App\Services\GoogleIdentite;
use App\Support\CookieConnexion;
use App\Support\MotDePasse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as RegleMotDePasse;

class AuthController extends Controller
{
    // Login
    public function login(Request $request)
{
    $request->validate([
        'email' => 'required|email',
        'password' => 'required|string',
    ]);

    // Deviner un mot de passe : 5 essais par compte et 20 par adresse, puis 15 minutes d'attente
    $cle = 'connexion:' . Str::lower(trim((string) $request->email));
    $cleIp = 'connexion-ip:' . $request->ip();
    if (RateLimiter::tooManyAttempts($cle, 5) || RateLimiter::tooManyAttempts($cleIp, 20)) {
        $attente = max(RateLimiter::availableIn($cle), RateLimiter::availableIn($cleIp));

        return response()->json([
            'message' => "Trop d'essais de connexion. Réessayez dans " . max(1, (int) ceil($attente / 60)) . ' minute(s).',
            'retry_after' => $attente,
        ], 429);
    }

    $user = User::whereRaw('lower(email) = ?', [Str::lower(trim((string) $request->email))])->first();

    // Sans compte, on vérifie quand même un mot de passe factice : la durée de la réponse
    // ne dit pas si l'adresse existe
    $juste = $user ? Hash::check($request->password, $user->password) : (bool) (Hash::make($request->password) && false);
    if (! $juste) {
        RateLimiter::hit($cle, 15 * 60);
        RateLimiter::hit($cleIp, 15 * 60);
        if ($user) {
            ActivityLog::record('login_echec', "Mot de passe refusé pour {$user->prenom} {$user->nom}", null, null, $user);
        }

        return response()->json(['message' => 'Identifiants incorrects.'], 401);
    }
    RateLimiter::clear($cle);

    // (optionnel) bloquer si compte désactivé
    if (isset($user->actif) && !$user->actif) {
        return response()->json(['message' => 'Compte désactivé.'], 403);
    }

    return $this->ouvrirSession($request, $user);
}

    /**
     * POST /api/auth/google : connexion avec le bouton « Continuer avec Google ».
     *
     * Compte trouvé (par identifiant Google, sinon par email) : il est relié à
     * Google, son email est tenu pour confirmé, et la session s'ouvre comme
     * avec un mot de passe. Aucun compte : on renvoie le profil Google pour que
     * l'écran d'inscription propose de créer l'agence (rien n'est créé ici).
     */
    public function google(Request $request, GoogleIdentite $google)
    {
        $request->validate(['credential' => 'required|string|max:4096']);

        if (! GoogleIdentite::configuree()) {
            return response()->json(['message' => "La connexion avec Google n'est pas activée."], 503);
        }

        try {
            $id = $google->verifier((string) $request->input('credential'));
        } catch (GoogleIdentiteInvalide $e) {
            return response()->json(['message' => $e->getMessage()], 401);
        }

        $user = User::where('google_id', $id['sub'])->first()
            ?? User::whereRaw('lower(email) = ?', [Str::lower($id['email'])])->first();

        if (! $user) {
            return response()->json([
                'nouveau' => true,
                'message' => "Aucun compte n'utilise l'adresse {$id['email']}. Créez votre agence pour continuer.",
                'profil'  => ['email' => $id['email'], 'prenom' => $id['prenom'], 'nom' => $id['nom']],
            ]);
        }

        // Compte déjà relié à un AUTRE compte Google : on ne le détourne pas
        if ($user->google_id && $user->google_id !== $id['sub']) {
            return response()->json(['message' => 'Ce compte est relié à un autre compte Google. Connectez-vous avec votre mot de passe.'], 409);
        }

        if (isset($user->actif) && ! $user->actif) {
            return response()->json(['message' => 'Compte désactivé.'], 403);
        }

        // Adresse jamais confirmée, ou mot de passe provisoire : quelqu'un d'autre a pu choisir ou
        // connaître ce mot de passe. La personne qui prouve avoir l'adresse repart d'un compte à elle.
        if (! $user->email_verified_at || $user->must_change_password) {
            $user->forceFill(['password' => Hash::make(Str::password(40)), 'must_change_password' => false]);
            Connexions::couper($user);
            DoubleVerification::retirer($user);
        }

        // Google a confirmé l'adresse : compte relié, email tenu pour vérifié
        $user->forceFill([
            'google_id'         => $id['sub'],
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();
        RateLimiter::clear('connexion:' . Str::lower($user->email));

        return $this->ouvrirSession($request, $user, 'Google');
    }

    /** Réponse de connexion, ou demande du code quand la double vérification est active. */
    private function ouvrirSession(Request $request, User $user, ?string $via = null)
    {
        if (DoubleVerification::active($user)) {
            return response()->json(['double' => true, 'defi' => DoubleVerification::defi($user, $via),
                'message' => 'Saisissez le code de votre application.']);
        }

        return $this->connecter($request, $user, $via);
    }

    /** POST /login/double : le code de l'application (ou un code de secours) termine la connexion. */
    public function loginDouble(Request $request)
    {
        $data = $request->validate(['defi' => 'required|string|max:4096', 'code' => 'required|string|max:30'],
            ['code.required' => 'Saisissez le code à 6 chiffres.']);
        $lu = DoubleVerification::lireDefi($data['defi']);
        if (! $lu) {
            return response()->json(['code' => 'defi_expire', 'message' => 'Cette connexion a expiré. Recommencez avec votre mot de passe.'], 410);
        }
        [$user, $via] = $lu;
        $cle = 'double:' . $user->id;
        if (RateLimiter::tooManyAttempts($cle, 5)) {
            return response()->json(['message' => "Trop d'essais. Réessayez dans " . max(1, (int) ceil(RateLimiter::availableIn($cle) / 60)) . ' minute(s).'], 429);
        }
        if (! DoubleVerification::verifier($user, $data['code'])) {
            RateLimiter::hit($cle, 15 * 60);
            ActivityLog::record('login_echec', "Code de connexion refusé pour {$user->prenom} {$user->nom}", null, null, $user);

            return response()->json(['message' => "Ce code n'est pas le bon, ou il a déjà servi."], 422);
        }
        RateLimiter::clear($cle);

        return $this->connecter($request, $user, $via);
    }

    private function connecter(Request $request, User $user, ?string $via)
    {
        return Connexions::ouvrir($request, $user, [
            'message' => $user->role === 'admin' ? 'Bienvenue Administrateur !' : 'Bienvenue !',
            'user' => [
                'id' => $user->id,
                'nom' => $user->nom,
                'prenom' => $user->prenom,
                'email' => $user->email,
                'telephone' => $user->telephone,
                'role' => $user->role,
                'actif' => $user->actif ?? 1,
                'must_change_password' => (bool)($user->must_change_password ?? false),
                // Sans elle, la photo de profil disparaissait à chaque reconnexion
                'photo_url' => $user->photo_url,
            ],
        ], $via);
    }

public function me(Request $request)
{
    return response()->json($request->user()->toArray() + ['double_verification' => DoubleVerification::active($request->user())]);
}

    /**
     * Renvoyer l'email de vérification au user authentifié.
     * Régénère un token si besoin et relance le mail de bienvenue.
     * Rate-limité (1 envoi / 60s) côté route.
     */
    public function resendVerificationEmail(Request $request)
    {
        $user = $request->user();

        // Déjà vérifié → rien à faire
        if ($user->email_verified_at) {
            return response()->json([
                'message'  => 'Votre email est déjà vérifié.',
                'verified' => true,
            ]);
        }

        // Un lien neuf à chaque demande : les précédents ne marchent plus
        $user->forceFill(['email_verification_token' => Str::random(48), 'email_verification_envoye_le' => now()])->save();

        try {
            Mail::to($user->email)->send(
                new \App\Mail\ConfirmationAdresseMail($user, $user->email_verification_token)
            );
        } catch (\Throwable $e) {
            Log::warning('Resend verification email failed', [
                'user_id' => $user->id,
                'error'   => $e->getMessage(),
            ]);
            return response()->json([
                'message' => "Impossible d'envoyer l'email pour le moment. Réessayez dans quelques minutes.",
            ], 500);
        }

        return response()->json([
            'message' => "Un nouvel email de vérification a été envoyé à {$user->email}.",
        ]);
    }

    // Logout (révocation du token)
    public function logout(Request $request)
    {
        $user = $request->user();
        ActivityLog::record('logout', "Déconnexion de {$user->prenom} {$user->nom}");

        $user->currentAccessToken()->delete();

        return response()->json(['message' => 'Déconnexion réussie.'])->withCookie(CookieConnexion::retirer($request));
    }

    // Renouveler le token (si nécessaire)
    public function refresh(Request $request)
    {
        // La connexion est remplacée, pas multipliée
        return Connexions::renouveler($request);
    }

    /** POST /session/cookie : la connexion gardée par le navigateur passe dans le cookie protégé. */
    public function versCookie(Request $request)
    {
        return Connexions::versCookie($request, $request->user()->currentAccessToken());
    }

    // Envoyer le lien de réinitialisation
    public function sendResetLink(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        // Laravel génère un token, le stocke en BD et envoie l'email automatiquement
        $status = Password::sendResetLink($request->only('email'));

        return response()->json([
            'message' => 'Si cet email existe, un lien de réinitialisation a été envoyé.',
        ]);
    }

    // Réinitialiser le mot de passe avec validation du token
    public function resetPassword(Request $request)
    {
        $request->validate([
            'email'                 => 'required|email',
            'token'                 => 'required|string',
            'password'              => ['required', 'string', 'confirmed', RegleMotDePasse::defaults()],
            'password_confirmation' => 'required|string',
        ], MotDePasse::MESSAGES);

        // Password::reset() vérifie que le token correspond à l'email en BD et qu'il n'a pas expiré
        $nouveau = function (User $user, string $password) {
            // Le mot de passe vient d'être choisi par l'utilisateur lui-même : plus rien à changer
            $user->forceFill(['password' => Hash::make($password), 'must_change_password' => false])->save();
            // Toutes les connexions ouvertes s'arrêtent, et la personne est prévenue
            Connexions::couper($user);
            AlerteSecuriteMail::motDePasse($user);
        };
        $champs = $request->only('email', 'password', 'password_confirmation', 'token');
        $status = Password::reset($champs, $nouveau);
        // Lien d'invitation d'un membre (ou de réinitialisation par un responsable) : valable 3 jours
        if ($status === Password::INVALID_TOKEN) {
            $status = Password::broker('invitations')->reset($champs, $nouveau);
        }

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'message' => 'Token invalide ou expiré. Veuillez refaire une demande de réinitialisation.',
            ], 422);
        }

        return response()->json(['message' => 'Mot de passe réinitialisé avec succès.']);
    }

    private function envoyerConfirmation(User $user): void
    {
        defer(function () use ($user) {
            try {
                Mail::to($user->email)->send(new \App\Mail\ConfirmationAdresseMail($user, (string) $user->email_verification_token));
            } catch (\Throwable $e) {
                Log::warning('Confirmation de la nouvelle adresse non envoyée', ['user_id' => $user->id, 'erreur' => $e->getMessage()]);
            }
        });
    }

    /**
     * Met à jour les informations du profil de l'utilisateur connecté.
     * (nom, prénom, email) — N'affecte PAS le mot de passe.
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Non authentifié.'], 401);
        }

        $data = $request->validate([
            'nom'       => 'sometimes|nullable|string|max:100',
            'prenom'    => 'sometimes|nullable|string|max:100',
            'email'     => ['sometimes', 'required', \App\Support\Saisie::EMAIL, 'max:191', 'unique:users,email,' . $user->id],
            'telephone' => ['sometimes', ...User::REGLE_TELEPHONE],
            'current_password' => 'nullable|string|max:190',
        ], ['telephone.regex' => "Ce numéro WhatsApp n'est pas valide.", 'email.unique' => 'Cette adresse est déjà utilisée par un autre compte.']);

        // Changer d'adresse, c'est changer la clé du compte : mot de passe demandé, nouvelle
        // adresse à confirmer, ancienne adresse prévenue
        $ancienne = $user->email;
        $change = isset($data['email']) && Str::lower($data['email']) !== Str::lower($ancienne);
        if ($change) {
            MotDePasse::confirmer($user, $data['current_password'] ?? null);
        }
        unset($data['current_password']);
        $user->fill($data);
        if ($change) {
            $user->forceFill(['email_verified_at' => null, 'google_id' => null, 'email_verification_token' => Str::random(48), 'email_verification_envoye_le' => now()]);
        }
        $user->save();
        if ($change) {
            AlerteSecuriteMail::adresse($user, $ancienne);
            $this->envoyerConfirmation($user);
        }

        ActivityLog::record(
            'profile_update',
            "Mise à jour du profil par {$user->prenom} {$user->nom}"
        );

        return response()->json([
            'message' => $change ? "Profil enregistré. Confirmez votre nouvelle adresse avec le lien envoyé à {$user->email}." : 'Profil mis à jour avec succès.',
            'email_a_confirmer' => $change,
            'user' => [
                'id'     => $user->id,
                'nom'    => $user->nom,
                'prenom' => $user->prenom,
                'email'  => $user->email,
                'telephone' => $user->telephone,
                'role'   => $user->role,
                'actif'  => $user->actif ?? 1,
                'photo_url' => $user->photo_url,
            ],
        ]);
    }

    /**
     * Photo de profil de la personne connectée : remplace l'ancienne.
     * Le front l'envoie déjà recadrée en carré ; on accepte quand même une photo
     * brute de téléphone (5 Mo au plus). Pas de SVG : il peut contenir du code.
     */
    public function uploadPhoto(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'photo' => 'required|file|mimes:png,jpg,jpeg,webp|mimetypes:image/png,image/jpeg,image/webp|max:5120',
        ], [
            'photo.required'  => 'Choisissez une photo.',
            'photo.file'      => 'Choisissez une photo.',
            'photo.mimes'     => 'Formats acceptés : JPG, PNG ou WebP.',
            'photo.mimetypes' => 'Formats acceptés : JPG, PNG ou WebP.',
            'photo.max'       => 'La photo ne doit pas dépasser 5 Mo.',
        ]);

        $ancienne = $user->photo_path;
        $fichier  = $request->file('photo');
        // Extension tirée du contenu réel, pas du nom donné par le navigateur
        $nom = sprintf('user-%d-%s.%s', $user->id, Str::lower(Str::random(10)), $fichier->extension());
        $chemin = $fichier->storeAs('user-photos', $nom, 'public');

        $user->forceFill(['photo_path' => $chemin])->save();

        if ($ancienne && $ancienne !== $chemin) {
            Storage::disk('public')->delete($ancienne);
        }

        ActivityLog::record('profile_photo_update', 'Photo de profil mise à jour', $user);

        return response()->json([
            'message' => 'Photo de profil enregistrée.',
            'user'    => $user->fresh(),
        ]);
    }

    /** Retire la photo de profil : les initiales reviennent. */
    public function deletePhoto(Request $request)
    {
        $user = $request->user();

        if ($user->photo_path) {
            Storage::disk('public')->delete($user->photo_path);
            $user->forceFill(['photo_path' => null])->save();
            ActivityLog::record('profile_photo_delete', 'Photo de profil retirée', $user);
        }

        return response()->json([
            'message' => 'Photo de profil retirée.',
            'user'    => $user->fresh(),
        ]);
    }

    /**
     * Change le mot de passe de l'utilisateur connecté.
     * Vérifie l'ancien mot de passe avant d'appliquer le nouveau.
     */
    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password'      => 'required|string',
            'password'              => ['required', 'string', 'confirmed', RegleMotDePasse::defaults()],
            'password_confirmation' => 'required|string',
        ], MotDePasse::MESSAGES);

        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Non authentifié.'], 401);
        }

        MotDePasse::confirmer($user, $request->input('current_password'));

        // Empêcher de réutiliser le même mot de passe
        if (Hash::check($request->input('password'), $user->password)) {
            return response()->json([
                'message' => 'Le nouveau mot de passe doit être différent de l\'ancien.',
            ], 422);
        }

        // Mettre à jour + reset du flag must_change_password
        $user->forceFill([
            'password' => Hash::make($request->input('password')),
            'must_change_password' => false,
        ])->save();

        // Révoquer tous les autres tokens pour forcer reconnexion ailleurs (optionnel)
        // On garde le token courant pour ne pas déconnecter l'utilisateur en cours
        $currentTokenId = optional($user->currentAccessToken())->id;
        if ($currentTokenId) {
            $user->tokens()->where('id', '!=', $currentTokenId)->delete();
        }

        AlerteSecuriteMail::motDePasse($user);
        ActivityLog::record(
            'password_change',
            "Changement de mot de passe par {$user->prenom} {$user->nom}"
        );

        return response()->json(['message' => 'Mot de passe mis à jour avec succès.']);
    }

    /**
     * GET /me/sessions
     * Liste toutes les sessions actives de l'utilisateur connecté.
     */
    public function sessions(Request $request)
    {
        $user = $request->user();
        $currentTokenId = optional($user->currentAccessToken())->id;

        $sessions = $user->tokens()
            ->orderByDesc('last_used_at')
            ->orderByDesc('created_at')
            ->get()
            ->map(function ($t) use ($currentTokenId) {
                return [
                    'id'           => $t->id,
                    'name'         => $t->name,
                    'user_agent'   => $t->user_agent,
                    'ip_address'   => $t->ip_address,
                    'last_used_at' => $t->last_used_at,
                    'created_at'   => $t->created_at,
                    'is_current'   => $t->id === $currentTokenId,
                    'device'       => Connexions::appareil((string) $t->user_agent),
                ];
            });

        return response()->json(['sessions' => $sessions]);
    }

    /**
     * DELETE /me/sessions/{id}
     * Révoque (supprime) une session précise. Bloque la révocation de la session courante.
     */
    public function revokeSession(Request $request, $id)
    {
        $user = $request->user();
        $currentTokenId = optional($user->currentAccessToken())->id;

        if ((int) $id === (int) $currentTokenId) {
            return response()->json([
                'message' => 'Vous ne pouvez pas révoquer votre session courante. Utilisez "Déconnexion" à la place.',
            ], 422);
        }

        $deleted = $user->tokens()->where('id', $id)->delete();
        if (!$deleted) {
            return response()->json(['message' => 'Session introuvable.'], 404);
        }

        return response()->json(['message' => 'Session révoquée.']);
    }

    /**
     * DELETE /me/sessions
     * Révoque toutes les sessions SAUF la courante.
     */
    public function revokeAllOtherSessions(Request $request)
    {
        $user = $request->user();
        $currentTokenId = optional($user->currentAccessToken())->id;

        $deleted = $user->tokens()->where('id', '!=', $currentTokenId)->delete();

        return response()->json([
            'message' => "{$deleted} session(s) révoquée(s).",
            'revoked' => $deleted,
        ]);
    }
}
