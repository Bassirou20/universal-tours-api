<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Schema;

/**
 * Service de notifications avec isolation multi-tenancy.
 *
 * L'auteur d'une action (utilisateur connecté) n'est pas notifié par notifyAll /
 * notifyAdmins.
 *
 * Toutes les méthodes (sauf notifyUser) sont SCOPÉES par agence :
 *  - notifyAll() ne notifie QUE les users de l'agence courante
 *  - notifyAdmins() ne notifie QUE les admins de l'agence courante
 *  - notifyUser() notifie un user précis (pas de scope car id explicite)
 *
 * L'agence est résolue depuis :
 *  - le paramètre $agencyId si fourni (utile pour les commands cron)
 *  - Tenant::id() (le tenant courant via le middleware)
 *  - sinon → exception (refus de notifier sans contexte agence, pour éviter
 *    les fuites cross-agence comme c'était le cas avant la multi-tenancy)
 */
class NotificationService
{
    /** Des phrases courtes, les vides ignorées : « Dakar, 2 places. Relancez le client. » */
    public static function phrases(?string ...$phrases): ?string
    {
        $p = array_filter(array_map(fn (?string $x) => trim((string) $x), $phrases), fn (string $x) => $x !== '');

        return $p === [] ? null : implode(' ', array_map(fn (string $x) => preg_match('/[.!?…]$/u', $x) ? $x : $x . '.', $p));
    }

    /** « Fatou Sarr », ou le texte de remplacement quand la fiche n'a pas de client. */
    public static function nom(?object $personne, string $sinon = 'Client sans nom'): string
    {
        return trim(($personne->prenom ?? '') . ' ' . ($personne->nom ?? '')) ?: $sinon;
    }

    /** « 1 place », « 3 places » */
    public static function pluriel(int $n, string $mot): string
    {
        return $n . ' ' . $mot . ($n > 1 ? 's' : '');
    }

    /**
     * Notifie tous les utilisateurs actifs de l'agence courante.
     */
    public static function notifyAll(
        string $type,
        string $title,
        ?string $body = null,
        ?string $url = null,
        ?array $data = null,
        ?int $agencyId = null,
    ): void {
        $agencyId = self::resolveAgencyId($agencyId);

        $userIds = User::query()
            ->where('agency_id', $agencyId)
            ->when(Schema::hasColumn('users', 'actif'), fn ($q) => $q->where('actif', 1))
            ->pluck('id');

        self::createMany(self::sansAuteur($userIds->all()), $type, $title, $body, $url, $data, $agencyId);
    }

    /**
     * Notifie uniquement les administrateurs (owner + admin) de l'agence courante.
     */
    public static function notifyAdmins(
        string $type,
        string $title,
        ?string $body = null,
        ?string $url = null,
        ?array $data = null,
        ?int $agencyId = null,
    ): void {
        $agencyId = self::resolveAgencyId($agencyId);

        $userIds = User::query()
            ->where('agency_id', $agencyId)
            ->whereIn('role', [User::ROLE_OWNER, User::ROLE_ADMIN])
            ->when(Schema::hasColumn('users', 'actif'), fn ($q) => $q->where('actif', 1))
            ->pluck('id');

        self::createMany(self::sansAuteur($userIds->all()), $type, $title, $body, $url, $data, $agencyId);
    }

    /**
     * Notifie un utilisateur précis (le user_id explicite est de confiance).
     * L'agency_id est récupéré directement du user pour garantir la cohérence.
     */
    public static function notifyUser(
        int $userId,
        string $type,
        string $title,
        ?string $body = null,
        ?string $url = null,
        ?array $data = null,
    ): void {
        $user = User::find($userId);
        if (! $user) return;

        // Pas de contexte agence requis : on prend celui du user destinataire.
        self::createMany([$userId], $type, $title, $body, $url, $data, $user->agency_id);
    }

    /**
     * Diffuse une notification à TOUTES les agences (broadcast plateforme).
     *
     * Réservé au super_admin (annonces globales : maintenance, nouveautés…).
     * Hors-tenant : on insère une notification par utilisateur ciblé, avec
     * l'agency_id propre à chacun (pas de fuite cross-agence : chaque user ne
     * voit que sa propre ligne).
     *
     * @param string $audience 'all' (tous les users actifs) ou 'admins' (owner+admin)
     * @return int Nombre de notifications créées
     */
    public static function broadcastToAllAgencies(
        string $type,
        string $title,
        ?string $body = null,
        ?string $url = null,
        ?array $data = null,
        string $audience = 'admins',
    ): int {
        $query = User::query()
            ->whereNotNull('agency_id')
            ->where('role', '!=', User::ROLE_SUPER_ADMIN)
            // Pas d'annonce aux agences placées dans la corbeille
            ->whereHas('agency')
            ->when(Schema::hasColumn('users', 'actif'), fn ($q) => $q->where('actif', 1));

        if ($audience === 'admins') {
            $query->whereIn('role', [User::ROLE_OWNER, User::ROLE_ADMIN]);
        }

        $now = now();
        $created = 0;

        // Insertion par paquets pour rester économe en mémoire/SQL.
        $query->select('id', 'agency_id')->chunk(500, function ($users) use (
            $type, $title, $body, $url, $data, $now, &$created
        ) {
            $rows = $users->map(fn ($u) => [
                'agency_id'  => $u->agency_id,
                'user_id'    => $u->id,
                'type'       => $type,
                'title'      => $title,
                'body'       => $body,
                'url'        => $url,
                'data'       => self::avecActeur($data),
                'read_at'    => null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

            Notification::insert($rows);
            $created += count($rows);
        });

        return $created;
    }

    /**
     * Notifie tous les super_admins de la plateforme (niveau plateforme,
     * hors agence). Utilisé pour les évènements globaux : nouvelle agence
     * inscrite, nouvel abonnement payé, etc.
     *
     * Les notifications créées portent agency_id = null (le super_admin
     * n'appartient à aucune agence ; il les lit sans filtre de tenant).
     */
    public static function notifySuperAdmins(
        string $type,
        string $title,
        ?string $body = null,
        ?string $url = null,
        ?array $data = null,
    ): void {
        $userIds = User::query()
            ->where('role', User::ROLE_SUPER_ADMIN)
            ->when(Schema::hasColumn('users', 'actif'), fn ($q) => $q->where('actif', 1))
            ->pluck('id');

        if ($userIds->isEmpty()) return;

        $now = now();
        $rows = $userIds->map(fn ($uid) => [
            'agency_id'  => null,
            'user_id'    => $uid,
            'type'       => $type,
            'title'      => $title,
            'body'       => $body,
            'url'        => $url,
            'data'       => self::avecActeur($data),
            'read_at'    => null,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        // insert() brut : contourne l'auto-injection agency_id du trait
        // (on veut explicitement null pour une notif plateforme).
        Notification::insert($rows);
    }

    /**
     * Ajoute l'auteur de l'action (utilisateur connecté) aux données de la
     * notification : le détail affiche « Enregistré par … ».
     */
    private static function avecActeur(?array $data): ?string
    {
        $u = auth()->user();
        if ($u && ! isset($data['acteur'])) {
            $data = (array) $data;
            $data['acteur'] = [
                'id'   => $u->id,
                'nom'  => trim(($u->prenom ?? '') . ' ' . ($u->nom ?? '')) ?: $u->email,
                'role' => $u->role,
            ];
        }
        return $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null;
    }

    /**
     * Retire l'utilisateur connecté (auteur de l'action) des destinataires : on
     * ne se notifie pas soi-même de ce que l'on vient de faire. Sans utilisateur
     * connecté (tâches planifiées), tout le monde est notifié.
     */
    private static function sansAuteur(array $userIds): array
    {
        $auteur = auth()->id();
        return $auteur ? array_values(array_filter($userIds, fn ($id) => (int) $id !== (int) $auteur)) : $userIds;
    }

    /**
     * Résout l'agency_id à utiliser (paramètre explicite ou tenant courant).
     *
     * @throws \RuntimeException si aucun contexte agence n'est défini.
     */
    private static function resolveAgencyId(?int $agencyId): int
    {
        $resolved = $agencyId ?? Tenant::id();

        if ($resolved === null) {
            throw new \RuntimeException(
                'NotificationService : aucun agency_id résolu. '
                . 'Définis Tenant::set() ou passe $agencyId explicitement.'
            );
        }

        return $resolved;
    }

    /**
     * Insertion bulk pour limiter les requêtes.
     * Inclut agency_id sur chaque ligne (sinon violation de contrainte NOT NULL).
     */
    protected static function createMany(
        array $userIds,
        string $type,
        string $title,
        ?string $body,
        ?string $url,
        ?array $data,
        ?int $agencyId = null,
    ): void {
        if (empty($userIds) || $agencyId === null) return;

        $now = now();
        $rows = collect($userIds)->map(fn ($uid) => [
            'agency_id'  => $agencyId,
            'user_id'    => $uid,
            'type'       => $type,
            'title'      => $title,
            'body'       => $body,
            'url'        => $url,
            'data'       => self::avecActeur($data),
            'read_at'    => null,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        Notification::insert($rows);
    }
}
