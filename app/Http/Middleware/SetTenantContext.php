<?php

namespace App\Http\Middleware;

use App\Models\AccesSupport;
use App\Models\Agency;
use App\Models\User;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware multi-tenancy — définit le "tenant courant" (= agence) en début de requête.
 *
 * Règles :
 *  1. User normal (owner/admin/agent) → tenant = son agence (user->agency_id)
 *  2. Super_admin sans X-Agency-Id → tenant = NULL (vue cross-agences)
 *  3. Super_admin avec X-Agency-Id valide → tenant = cette agence (mode impersonate)
 *
 * Vérifications de sécurité :
 *  - Si user normal a un agency_id NULL → 403 (state incohérent, ne devrait jamais arriver)
 *  - Si l'agence est `suspended` ou `canceled` → 403 avec message clair
 *  - Si super_admin demande une agence inexistante → 404
 *
 * À appliquer APRÈS auth:sanctum (a besoin de $request->user()).
 */
class SetTenantContext
{
    /**
     * Ce qu'un super-admin peut ouvrir sans être entré dans une agence : la plateforme et son
     * propre compte. Tout le reste (clients, réservations, factures…) appartient à une agence.
     */
    private const SANS_AGENCE = [
        'api/super-admin/*', 'api/me', 'api/me/*', 'api/logout', 'api/profile', 'api/password/change',
        'api/email/resend-verification', 'api/double-verification', 'api/double-verification/*',
        'api/notifications', 'api/notifications/*', 'api/activity-logs',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        // Sans user authentifié, on ne définit pas de tenant (laisser le contrôleur gérer).
        // Ne devrait pas arriver car ce middleware tourne après auth:sanctum.
        if (! $user) {
            return $next($request);
        }

        // ─── Cas 1 : Super-admin ─────────────────────────────────────────────
        if ($user->role === User::ROLE_SUPER_ADMIN) {
            return $this->handleSuperAdmin($request, $next);
        }

        // ─── Cas 2 : User normal — DOIT avoir une agency_id ──────────────────
        if (! $user->agency_id) {
            return response()->json([
                'message' => "Votre compte n'est relié à aucune agence. Écrivez-nous pour que nous le corrigions.",
            ], 403);
        }

        $agency = Agency::find($user->agency_id);

        if (! $agency) {
            return response()->json([
                'message' => "L'agence de votre compte n'existe plus. Écrivez-nous pour comprendre ce qui s'est passé.",
            ], 403);
        }

        // Bloquer l'accès si l'agence est suspendue ou résiliée
        if (! $agency->canAccessApp()) {
            return response()->json([
                'message' => $this->humanReadableStatus($agency->status),
                'status'  => $agency->status,
                'reason'  => $this->humanReadableStatus($agency->status),
            ], 403);
        }

        // Tenant défini = agence du user
        Tenant::set($agency->id, false);

        return $next($request);
    }

    /**
     * Gestion spécifique du super_admin (peut consulter n'importe quelle agence).
     */
    protected function handleSuperAdmin(Request $request, Closure $next): Response
    {
        $requestedAgencyId = $request->header('X-Agency-Id');

        if (! $requestedAgencyId) {
            // Sans agence choisie, aucun filtre d'agence ne s'applique : on n'ouvre donc que la plateforme.
            // Sinon ce compte lirait et modifierait les données de toutes les agences sans leur accord.
            if (! $request->is(...self::SANS_AGENCE)) {
                return response()->json([
                    'message' => "Choisissez d'abord une agence : ses données ne s'ouvrent qu'avec l'accord de son propriétaire. Demandez-lui l'accès depuis la liste des agences.",
                    'code'    => 'agence_requise',
                ], 403);
            }
            Tenant::set(null, true);
            return $next($request);
        }

        $agency = Agency::find($requestedAgencyId);

        if (! $agency) {
            return response()->json([
                'message' => "Agence #{$requestedAgencyId} introuvable.",
            ], 404);
        }

        // Entrer dans une agence demande l'accord de son propriétaire, pour un temps donné
        // (AccesSupport). Les pages de la plateforme (/super-admin/...) n'en dépendent pas.
        if (! $request->is('api/super-admin/*') && ! AccesSupport::permis($agency->id, (int) $request->user()->id)) {
            return response()->json([
                'message' => "Le propriétaire de « {$agency->name} » ne vous a pas ouvert son agence, ou l'accès a pris fin. Demandez-lui l'accès depuis la liste des agences.",
                'code'    => 'acces_support_requis',
            ], 403);
        }

        // Une fois l'accès accordé, même une agence suspendue s'ouvre (pour régler le problème)
        Tenant::set($agency->id, true);
        return $next($request);
    }

    /**
     * Message lisible selon le statut de l'agence.
     */
    protected function humanReadableStatus(string $status): string
    {
        return match ($status) {
            Agency::STATUS_SUSPENDED => 'Votre agence a été suspendue. Régularisez votre paiement ou contactez le support.',
            Agency::STATUS_CANCELED  => 'Votre abonnement a été résilié. Contactez le support pour réactiver.',
            default                  => 'Statut inconnu.',
        };
    }
}
