<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Mail\AlerteSecuriteMail;
use App\Models\User;
use App\Services\Connexions;
use App\Services\NotificationService;
use App\Support\Csv;
use App\Support\MotDePasse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $perPage = (int) $request->get('per_page', 20);

        // ── Multi-tenancy : limiter à l'agence courante (sauf super_admin) ───
        // Le modèle User n'a pas le trait BelongsToAgency pour pouvoir authentifier
        // sans contexte tenant. On scope donc manuellement ici.
        $q = User::query()->orderByDesc('id');
        if (! is_super_admin()) {
            $q->where('agency_id', tenant_id());
        }

        // Rôle : accepte un seul role OU un tableau roles[]
        if ($request->filled('role')) {
            $q->where('role', $request->get('role'));
        } elseif ($request->has('roles')) {
            $roles = (array) $request->get('roles');
            $roles = array_filter(array_map('strval', $roles));
            if (!empty($roles)) {
                $q->whereIn('role', $roles);
            }
        }

        if ($request->filled('actif')) {
            $actif = $request->get('actif');
            $q->where('actif', (int) $actif);
        }

        // Filtre par date de création
        if ($request->filled('date_from')) {
            try {
                $q->whereDate('created_at', '>=', \Carbon\Carbon::parse($request->get('date_from'))->toDateString());
            } catch (\Exception $e) { /* ignore */ }
        }
        if ($request->filled('date_to')) {
            try {
                $q->whereDate('created_at', '<=', \Carbon\Carbon::parse($request->get('date_to'))->toDateString());
            } catch (\Exception $e) { /* ignore */ }
        }

        if ($request->filled('q')) {
            $s = $request->get('q');
            $q->where(function($w) use ($s) {
                $w->where('nom','like',"%$s%")
                  ->orWhere('prenom','like',"%$s%")
                  ->orWhere('email','like',"%$s%");
            });
        }

        $page = $q->paginate($perPage);

        // Transform in-place : conserve la forme paginator native attendue par
        // le frontend, tout en passant chaque user par UserResource (liste
        // blanche → plus de fuite de email_verification_token / agency interne).
        $page->getCollection()->transform(fn (User $user) => new UserResource($user));

        return $page;
    }

    /**
     * GET /users/export
     * Renvoie un CSV téléchargeable des utilisateurs (filtrable).
     */
    public function export(Request $request)
    {
        $q = User::query()->orderByDesc('id');
        if (! is_super_admin()) {
            $q->where('agency_id', tenant_id());
        }

        if ($request->filled('role')) {
            $q->where('role', $request->get('role'));
        } elseif ($request->has('roles')) {
            $roles = array_filter((array) $request->get('roles'));
            if (!empty($roles)) $q->whereIn('role', $roles);
        }

        if ($request->filled('actif')) $q->where('actif', (int) $request->get('actif'));

        if ($request->filled('date_from')) {
            try { $q->whereDate('created_at', '>=', \Carbon\Carbon::parse($request->get('date_from'))->toDateString()); }
            catch (\Exception $e) {}
        }
        if ($request->filled('date_to')) {
            try { $q->whereDate('created_at', '<=', \Carbon\Carbon::parse($request->get('date_to'))->toDateString()); }
            catch (\Exception $e) {}
        }

        if ($request->filled('q')) {
            $s = $request->get('q');
            $q->where(function($w) use ($s) {
                $w->where('nom','like',"%$s%")
                  ->orWhere('prenom','like',"%$s%")
                  ->orWhere('email','like',"%$s%");
            });
        }

        // Si des IDs sont passés (export d'une sélection), on filtre dessus
        if ($request->has('ids')) {
            $ids = array_filter(array_map('intval', (array) $request->get('ids')));
            if (!empty($ids)) $q->whereIn('id', $ids);
        }

        $users = $q->get();

        $filename = 'utilisateurs_' . now()->format('Y-m-d_His') . '.csv';

        return response()->streamDownload(function () use ($users) {
            $out = fopen('php://output', 'w');
            // BOM UTF-8 pour Excel
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, ['ID', 'Prénom', 'Nom', 'Email', 'Rôle', 'Actif', 'Dernière connexion', 'Créé le'], ';');

            foreach ($users as $u) {
                fputcsv($out, Csv::ligne([
                    $u->id,
                    $u->prenom ?? '',
                    $u->nom ?? '',
                    $u->email ?? '',
                    $u->role ?? '',
                    ($u->actif ? 'Oui' : 'Non'),
                    optional($u->last_login_at)->format('Y-m-d H:i'),
                    optional($u->created_at)->format('Y-m-d H:i'),
                ]), ';');
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * POST /users/bulk
     * Actions groupées : activate | deactivate | reset-password
     * Body: { action: string, ids: int[] }
     */
    public function bulk(Request $request)
    {
        $data = $request->validate([
            'action' => ['required', 'in:activate,deactivate'],
            'ids'    => ['required', 'array', 'min:1'],
            'ids.*'  => ['integer'],
        ]);

        $action = $data['action'];
        $ids    = array_filter(array_map('intval', $data['ids']));

        // Exclure le user courant pour éviter l'auto-désactivation
        $currentUserId = $request->user()->id;
        $ids = array_values(array_filter($ids, fn ($i) => $i !== $currentUserId));

        if (empty($ids)) {
            return response()->json([
                'message' => 'Aucune action effectuée (votre compte ne peut pas être inclus).',
                'updated' => 0,
            ], 422);
        }

        // ── Multi-tenancy : un admin ne peut bulk-modifier que les users de son agence
        $baseQuery = User::query();
        if (! is_super_admin()) {
            $baseQuery->where('agency_id', tenant_id());
        }

        if ($action === 'activate') {
            if ($refus = $this->placeDisponible((clone $baseQuery)->whereIn('id', $ids)->where('actif', 0)->count())) {
                return $refus;
            }
            $updated = (clone $baseQuery)->whereIn('id', $ids)->update(['actif' => 1]);
        } else { // deactivate : jamais le propriétaire
            $cibles = (clone $baseQuery)->whereIn('id', $ids)->where('role', '!=', User::ROLE_OWNER)->get();
            $updated = User::whereKey($cibles->modelKeys())->update(['actif' => 0]);
            Connexions::couper(...$cibles);
        }

        return response()->json([
            'message' => "{$updated} utilisateur(s) " . ($action === 'activate' ? 'activé(s)' : 'désactivé(s)'),
            'updated' => $updated,
            'ids'     => $ids,
        ]);
    }

    public function store(StoreUserRequest $request)
    {
        $data = $request->validated();

        // ── Accès selon la formule : quota d'utilisateurs ────────────────────
        // Le super_admin (support) n'est pas limité. On bloque uniquement la
        // CRÉATION quand le quota est atteint (grandfathering : les agences déjà
        // au-delà de la limite ne sont pas cassées, seuls les nouveaux ajouts le
        // sont). Désactiver un utilisateur libère un siège.
        $agency = current_agency();
        if ($agency && ! is_super_admin() && ! $agency->canAddUser()) {
            return response()->json([
                'code'    => 'user_limit_reached',
                'message' => self::limiteAtteinte($agency) . ' Passez à une formule supérieure pour en ajouter davantage.',
                'limit'   => $agency->userLimit(),
                'current' => $agency->activeUsersCount(),
            ], 403);
        }

        $user = new User();
        // Multi-tenancy : le modèle User n'a PAS le trait BelongsToAgency (pour
        // pouvoir s'authentifier sans contexte tenant), donc AUCUNE auto-injection
        // de agency_id. On rattache donc explicitement le compte à l'agence
        // courante. Sans cela, agency_id resterait NULL et l'utilisateur serait
        // bloqué dès son login par SetTenantContext ("compte incohérent").
        $user->agency_id = tenant_id();
        $user->prenom = $data['prenom'] ?? null;
        $user->nom = $data['nom'] ?? null;
        $user->email = $data['email'];
        $user->telephone = $data['telephone'] ?? null;
        // Normalise le rôle legacy "employee" vers le rôle canonique "agent".
        $user->role = $this->normalizeRole($data['role'] ?? User::ROLE_AGENT);
        $user->actif = isset($data['actif']) ? (int) !!$data['actif'] : 1;
        // Sans mot de passe choisi : un mot de passe provisoire, à changer à la première connexion
        $provisoire = empty($data['password']) ? MotDePasse::provisoire() : null;
        $user->password = Hash::make($provisoire ?? $data['password']);
        $user->must_change_password = $provisoire !== null || ! empty($data['must_change_password']);
        // Compte créé par un admin de confiance (identifiants remis en main
        // propre, pas de tour par email) → email considéré comme vérifié.
        // Sans cela, l'agent serait bloqué par EnsureEmailVerified.
        $user->email_verified_at = now();
        $user->save();

        // Notif aux admins
        $fullName = trim(($user->prenom ?? '') . ' ' . ($user->nom ?? '')) ?: $user->email;
        NotificationService::notifyAdmins(
            type:  'user_created',
            title: "Nouvel utilisateur : {$fullName}",
            body:  NotificationService::phrases(
                "{$user->email} peut maintenant ouvrir votre agence, avec le rôle "
                    . ([User::ROLE_OWNER => 'propriétaire', User::ROLE_ADMIN => 'administrateur', User::ROLE_AGENT => 'agent', User::ROLE_COMPTABLE => 'comptable'][$user->role] ?? $user->role),
                "Si ce n'est pas normal, désactivez ce compte dans Utilisateurs",
            ),
            url:   "/users",
            data:  ['user_id' => $user->id],
        );

        // E-mail d'invitation : le nouveau membre choisit lui-même son mot de passe
        $invitation = self::envoyerLien($user, $request->user(), \App\Mail\InvitationMembreMail::INVITATION);

        // Même forme qu'avant (fiche à plat), avec le mot de passe provisoire montré une seule fois
        return response()->json((new UserResource($user))->resolve(request())
            + ($provisoire ? ['temp_password' => $provisoire] : [])
            + ['invitation_envoyee' => $invitation], 201);
    }

    /**
     * Le compte du propriétaire n'est géré que par lui-même (ou le support) : un admin ne
     * peut ni le réinitialiser (il pourrait alors s'y connecter), ni le désactiver, ni
     * changer son rôle.
     */
    private function protegerProprietaire(Request $request, User $cible): ?\Illuminate\Http\JsonResponse
    {
        if ($cible->role === User::ROLE_OWNER && ! in_array($request->user()->role, [User::ROLE_OWNER, User::ROLE_SUPER_ADMIN], true)) {
            return response()->json(['message' => 'Seul le propriétaire du compte agence peut modifier ce compte.'], 403);
        }

        return null;
    }

    /** « La formule Pro permet 5 utilisateurs actifs. » */
    private static function limiteAtteinte(\App\Models\Agency $agency): string
    {
        $n = (int) $agency->userLimit();

        return 'La formule ' . \App\Services\SubscriptionService::nom($agency->plan) . " permet {$n} utilisateur" . ($n > 1 ? 's actifs.' : ' actif.');
    }

    /** Réactiver un compte occupe une place de la formule, comme en créer un. */
    private function placeDisponible(int $combien = 1): ?\Illuminate\Http\JsonResponse
    {
        $agency = current_agency();
        if (! $agency || is_super_admin() || $combien <= 0) {
            return null;
        }
        $limite = $agency->userLimit();
        if ($limite !== null && $agency->activeUsersCount() + $combien > $limite) {
            return response()->json([
                'code' => 'user_limit_reached', 'limit' => $limite, 'current' => $agency->activeUsersCount(),
                'message' => self::limiteAtteinte($agency) . ' Désactivez un compte ou changez de formule.',
            ], 403);
        }

        return null;
    }

    /**
     * Convertit le rôle legacy "employee" vers le rôle canonique "agent".
     *
     * Le frontend historique poste encore "employee" ; le reste du système
     * (middleware role:, helpers isAdmin()/role:owner,admin) raisonne en
     * "agent". On normalise donc à l'écriture pour que la base converge vers
     * des rôles cohérents, sans casser l'ancien client.
     */
    private function normalizeRole(?string $role): string
    {
        return $role === 'employee' ? User::ROLE_AGENT : (string) $role;
    }

    /**
     * Vérifie qu'un user cible appartient à l'agence courante (sauf super_admin).
     * Renvoie 404 sinon (sécurité multi-tenancy).
     */
    private function assertSameAgency(User $target): void
    {
        if (is_super_admin()) return;
        if ($target->agency_id !== tenant_id()) {
            abort(404);
        }
    }

    public function show(User $user)
    {
        $this->assertSameAgency($user);
        return new UserResource($user);
    }

    public function update(UpdateUserRequest $request, User $user)
    {
        $this->assertSameAgency($user);
        if ($refus = $this->protegerProprietaire($request, $user)) {
            return $refus;
        }
        $data = $request->validated();
        // Le propriétaire reste propriétaire, et personne ne change son propre rôle
        if ($user->role === User::ROLE_OWNER || $request->user()->id === $user->id) {
            unset($data['role']);
        }
        if (array_key_exists('actif', $data) && ! $data['actif'] && $user->role === User::ROLE_OWNER) {
            return response()->json(['message' => 'Le propriétaire du compte agence ne peut pas être désactivé.'], 422);
        }
        if (array_key_exists('actif', $data) && $data['actif'] && ! $user->actif && ($refus = $this->placeDisponible())) {
            return $refus;
        }

        if (array_key_exists('prenom', $data)) $user->prenom = $data['prenom'];
        if (array_key_exists('nom', $data)) $user->nom = $data['nom'];
        if (array_key_exists('email', $data)) $user->email = $data['email'];
        if (array_key_exists('telephone', $data)) $user->telephone = $data['telephone'];
        if (array_key_exists('role', $data)) $user->role = $this->normalizeRole($data['role']);
        if (array_key_exists('actif', $data)) $user->actif = (int) !!$data['actif'];

        if (!empty($data['password'] ?? null)) {
            $user->password = Hash::make($data['password']);
        }
        $ancienne = (string) $user->getOriginal('email');

        if (array_key_exists('actif', $data)) {
            if ($request->user()->id === $user->id && (int)!!$data['actif'] === 0) {
                return response()->json(['message' => 'Vous ne pouvez pas désactiver votre propre compte.'], 422);
            }
            $user->actif = (int) !!$data['actif'];
        }


        $soi = $request->user()->id === $user->id;
        // Son propre email ou mot de passe se change depuis le profil, avec le mot de passe actuel
        if ($soi && $user->isDirty(['email', 'password'])) {
            return response()->json(['message' => 'Changez votre email ou votre mot de passe depuis votre profil.'], 422);
        }
        $adresse = $user->isDirty('email');
        $acces = $user->isDirty('password') || ! $user->actif;
        $user->save();

        // Compte désactivé ou mot de passe remplacé : ses appareils sont déconnectés aussitôt
        if ($acces && ! $soi) {
            Connexions::couper($user);
        }
        if ($adresse) {
            AlerteSecuriteMail::adresse($user, $ancienne);
        }

        return new UserResource($user);
    }

    // au lieu de supprimer: désactiver (option très pro)
        public function destroy(Request $request, User $user)
    {
        $this->assertSameAgency($user);

        // Empêcher auto-désactivation
        if ($request->user()->id === $user->id) {
            return response()->json(['message' => 'Vous ne pouvez pas désactiver votre propre compte.'], 422);
        }
        if ($user->role === User::ROLE_OWNER) {
            return response()->json(['message' => 'Le propriétaire du compte agence ne peut pas être désactivé.'], 422);
        }

        $user->actif = 0;
        $user->save();
        Connexions::couper($user);

        return response()->json(['message' => 'Utilisateur désactivé']);
    }

    /**
     * POST /users/{user}/reset-password
     * Génère un mot de passe temporaire, force le user à le changer au prochain login.
     * Retourne le mot de passe en clair UNE SEULE FOIS (à transmettre au user).
     */
    public function resetPassword(Request $request, User $user)
    {
        $this->assertSameAgency($user);

        if ($refus = $this->protegerProprietaire($request, $user)) {
            return $refus;
        }

        // Empêcher auto-reset (utiliser /password/change pour soi-même)
        if ($request->user()->id === $user->id) {
            return response()->json([
                'message' => 'Utilisez votre profil pour changer votre propre mot de passe.',
            ], 422);
        }

        $temp = MotDePasse::provisoire();

        $user->forceFill([
            'password' => Hash::make($temp),
            'must_change_password' => true,
        ])->save();

        // Révoquer tous les tokens du user (force reconnexion)
        $user->tokens()->delete();

        // Notif au user concerné
        \App\Services\NotificationService::notifyUser(
            $user->id,
            'password_reset',
            'Votre mot de passe a été changé par ' . \App\Services\NotificationService::nom($request->user(), 'un responsable'),
            "Vous allez devoir choisir le vôtre. Si vous n'avez rien demandé, parlez-en à votre responsable.",
            "/profile",
        );

        // Le membre reçoit aussi un lien pour choisir lui-même son nouveau mot de passe
        $lien = self::envoyerLien($user, $request->user(), \App\Mail\InvitationMembreMail::REINITIALISATION);

        return response()->json([
            'message'          => $lien
                ? "Mot de passe réinitialisé. {$user->email} a reçu un e-mail pour en choisir un nouveau ; vous pouvez aussi lui transmettre le mot de passe provisoire."
                : 'Mot de passe réinitialisé. Transmettez-le à l\'utilisateur.',
            'lien_envoye'      => $lien,
            'temp_password'    => $temp,
            'user_id'          => $user->id,
            'must_change_at_next_login' => true,
        ]);
    }

    /** Envoie au membre le lien « Choisir mon mot de passe » ; false si l'e-mail n'a pas pu partir. */
    private static function envoyerLien(User $membre, ?User $auteur, string $cas): bool
    {
        $agence = $membre->agency_id ? \App\Models\Agency::find($membre->agency_id) : null;
        if (! $agence || ! $membre->email) {
            return false;
        }
        try {
            \Illuminate\Support\Facades\Mail::to($membre->email)->send(new \App\Mail\InvitationMembreMail($membre, $agence, $auteur, $cas));

            return true;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Lien « choisir mon mot de passe » non parti', ['user_id' => $membre->id, 'erreur' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * GET /users/{user}/stats
     * Renvoie les KPI utiles : nb de réservations créées, CA généré, dernière connexion, etc.
     */
    public function stats(User $user)
    {
        // ── Sécurité multi-tenancy : empêcher un admin d'agence A de consulter
        //    les stats d'un user d'une agence B (sauf super_admin) ─────────────
        if (! is_super_admin() && $user->agency_id !== tenant_id()) {
            abort(404);
        }

        // ── On utilise désormais ActivityLog (Eloquent) au lieu de DB::table
        //    pour bénéficier du Global Scope multi-tenancy → pas de fuite cross-agence.

        // Activity logs récents (5 dernières actions)
        $recentActivities = \App\Models\ActivityLog::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get(['action', 'description', 'created_at'])
            ->toArray();

        // Nombre de réservations créées par cet user (via activity_logs)
        $reservationCount = \App\Models\ActivityLog::where('user_id', $user->id)
            ->where('action', 'like', '%reservation%')
            ->count();

        // Dernière activité
        $lastActivity = \App\Models\ActivityLog::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->value('created_at');

        return response()->json([
            'user_id'           => $user->id,
            'last_login_at'     => $user->last_login_at,
            'last_activity_at'  => $lastActivity,
            'reservations_count' => $reservationCount,
            'recent_activities' => $recentActivities,
            'created_at'        => $user->created_at,
            'must_change_password' => (bool)($user->must_change_password ?? false),
        ]);
    }

    /**
     * GET /equipe : les membres de l'agence, pour le filtre « Créé par » des
     * listes. Ouvert à toute l'équipe : juste le nom et la photo, ni email ni rôle.
     */
    public function equipe()
    {
        $agency = current_agency();
        if (! $agency) {
            return response()->json([]);
        }

        return response()->json(User::query()->where('agency_id', $agency->id)
            ->orderByDesc('actif')->orderBy('prenom')->orderBy('nom')
            ->get(['id', 'prenom', 'nom', 'photo_path', 'actif'])
            ->map(fn (User $u) => ['id' => $u->id, 'prenom' => $u->prenom, 'nom' => $u->nom, 'photo_url' => $u->photo_url, 'actif' => (bool) $u->actif]));
    }
}