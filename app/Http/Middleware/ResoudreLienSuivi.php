<?php

namespace App\Http\Middleware;

use App\Models\Agency;
use App\Models\LienSuivi;
use App\Services\SuiviClient;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accès public par lien de suivi : retrouve le lien par son empreinte et
 * enferme la requête dans l'agence du dossier (le scope multi-agences ferait
 * sinon AUCUN filtre, puisque personne n'est connecté).
 */
class ResoudreLienSuivi
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->route('token');
        $lien = preg_match('/^[A-Za-z0-9]{43}$/', $token)
            ? LienSuivi::withoutGlobalScopes()->where('token_hash', LienSuivi::empreinte($token))->first()
            : null;

        if (! $lien) {
            return response()->json(['code' => 'introuvable', 'message' => "Ce lien n'existe pas. Vérifiez l'adresse ou contactez votre agence."], 404);
        }

        Tenant::set($lien->agency_id, false);
        try {
            $agence = Agency::find($lien->agency_id);
            if (! $agence || ! $agence->canAccessApp()) {
                return response()->json(['code' => 'indisponible', 'message' => "Ce suivi n'est pas disponible pour le moment."], 410);
            }
            // Dossier supprimé (relation null, soft delete), lien coupé, ou formule sans le lien
            // de suivi (agence repassée en Standard) : le client voit « plus actif » et le contact de l'agence.
            if (! $agence->hasModule('suivi_client') || ! $lien->dossier() || ! $lien->utilisable()) {
                return response()->json([
                    'code' => 'expire', 'message' => "Ce lien n'est plus actif. Contactez votre agence pour en recevoir un nouveau.",
                    'agence' => SuiviClient::agence($agence),
                ], 410);
            }

            $request->attributes->set('lien', $lien);
            $response = $next($request);
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
            $response->headers->set('Referrer-Policy', 'no-referrer');
            $response->headers->set('X-Content-Type-Options', 'nosniff');

            return $response;
        } finally {
            Tenant::reset();
        }
    }
}
