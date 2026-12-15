<?php

namespace App\Http\Controllers\API;

use App\Exceptions\GoogleIdentiteInvalide;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\GoogleIdentite;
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

    if (!$user || !Hash::check($request->password, $user->password)) {
        RateLimiter::hit($cle, 15 * 60);
        RateLimiter::hit($cleIp, 15 * 60);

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

        // Google a confirmé l'adresse : compte relié, email tenu pour vérifié
        $user->forceFill([
            'google_id'         => $id['sub'],
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();
        RateLimiter::clear('connexion:' . Str::lower($user->email));

        return $this->ouvrirSession($request, $user, 'Google');
    }

    /** Crée le jeton de session et renvoie la réponse de connexion (mot de passe ou Google). */
    private function ouvrirSession(Request $request, User $user, ?string $via = null)
    {
        // Token "nommé" selon le device détecté (utile pour la liste sessions)
        $ua = (string) $request->userAgent();
        $tokenName = self::guessDeviceName($ua);
        $newToken = $user->createToken($tokenName, ['*'], self::finConnexion());
        $token = $newToken->plainTextToken;

        // Stocke user_agent + ip sur le token pour les sessions actives
        $newToken->accessToken->forceFill([
            'user_agent' => substr($ua, 0, 500),
            'ip_address' => $request->ip(),
        ])->save();

        // Track de la dernière connexion (Phase 1 amélioration users)
        $user->forceFill(['last_login_at' => now()])->save();

        // Passe $user explicitement car Auth::user() n'est pas défini avant la fin
        // du login (token Sanctum non encore résolu côté requête).
        ActivityLog::record('login', "Connexion de {$user->prenom} {$user->nom}" . ($via ? " (via {$via})" : ''), null, null, $user);

        return response()->json([
            'message' => $user->role === 'admin' ? 'Bienvenue Administrateur !' : 'Bienvenue !',
            'token' => $token,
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
        ]);
    }

public function me(Request $request)
{
    return response()->json($request->user());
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

        // (Re)génère un token si absent
        if (empty($user->email_verification_token)) {
            $user->forceFill(['email_verification_token' => Str::random(48)])->save();
        }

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

        return response()->json(['message' => 'Déconnexion réussie.']);
    }

    // Renouveler le token (si nécessaire)
    public function refresh(Request $request)
    {
        // La connexion est remplacée, pas multipliée
        $user = $request->user();
        $ancien = $user->currentAccessToken();
        $neuf = $user->createToken($ancien?->name ?? 'API Token', ['*'], self::finConnexion());
        $neuf->accessToken->forceFill(['user_agent' => $ancien?->user_agent, 'ip_address' => $request->ip()])->save();
        $ancien?->delete();

        return response()->json(['token' => $neuf->plainTextToken]);
    }

    /** Une connexion dure au plus `sanctum.expiration` minutes (30 jours par défaut). */
    private static function finConnexion(): ?\DateTimeInterface
    {
        $min = config('sanctum.expiration');

        return $min ? now()->addMinutes((int) $min) : null;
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
            'password'              => 'required|string|min:6|confirmed',
            'password_confirmation' => 'required|string',
        ]);

        // Password::reset() vérifie que le token correspond à l'email en BD et qu'il n'a pas expiré
        $nouveau = function (User $user, string $password) {
            // Le mot de passe vient d'être choisi par l'utilisateur lui-même : plus rien à changer
            $user->forceFill(['password' => Hash::make($password), 'must_change_password' => false])->save();
            // Révoquer tous les tokens Sanctum existants pour forcer une reconnexion
            $user->tokens()->delete();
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
            'email'     => 'sometimes|required|email|max:191|unique:users,email,' . $user->id,
            'telephone' => ['sometimes', ...User::REGLE_TELEPHONE],
        ], ['telephone.regex' => "Ce numéro WhatsApp n'est pas valide."]);

        $user->fill($data)->save();

        ActivityLog::record(
            'profile_update',
            "Mise à jour du profil par {$user->prenom} {$user->nom}"
        );

        return response()->json([
            'message' => 'Profil mis à jour avec succès.',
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
            'password'              => 'required|string|min:8|confirmed',
            'password_confirmation' => 'required|string',
        ], [
            'password.min'       => 'Le nouveau mot de passe doit faire au moins 8 caractères.',
            'password.confirmed' => 'La confirmation ne correspond pas au nouveau mot de passe.',
        ]);

        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Non authentifié.'], 401);
        }

        // Vérifier l'ancien mot de passe
        if (!Hash::check($request->input('current_password'), $user->password)) {
            return response()->json([
                'message' => 'Le mot de passe actuel est incorrect.',
            ], 422);
        }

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
                    'device'       => self::guessDeviceName((string) $t->user_agent),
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

    /**
     * Devine un nom lisible à partir du user agent (ex: "Chrome sur Windows").
     */
    protected static function guessDeviceName(string $ua): string
    {
        if ($ua === '') return 'Appareil inconnu';

        $browser = 'Navigateur';
        if (preg_match('/Edg\//i', $ua))            $browser = 'Edge';
        elseif (preg_match('/OPR\/|Opera/i', $ua))  $browser = 'Opera';
        elseif (preg_match('/Firefox\//i', $ua))    $browser = 'Firefox';
        elseif (preg_match('/Chrome\//i', $ua))     $browser = 'Chrome';
        elseif (preg_match('/Safari\//i', $ua))     $browser = 'Safari';

        $os = 'OS inconnu';
        if (preg_match('/Windows NT/i', $ua))       $os = 'Windows';
        elseif (preg_match('/Mac OS X|Macintosh/i', $ua)) $os = 'macOS';
        elseif (preg_match('/Android/i', $ua))      $os = 'Android';
        elseif (preg_match('/iPhone|iPad|iOS/i', $ua)) $os = 'iOS';
        elseif (preg_match('/Linux/i', $ua))        $os = 'Linux';

        return "{$browser} sur {$os}";
    }
}
