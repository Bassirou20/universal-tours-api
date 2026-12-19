<?php

namespace App\Http\Middleware;

use App\Models\Agency;
use App\Models\CotationLien;
use App\Models\LienSuivi;
use App\Services\SuiviClient;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accès public à une proposition par son lien secret : retrouve le lien par son empreinte
 * et enferme la requête dans l'agence de la cotation (personne n'est connecté).
 */
class ResoudreLienProposition
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->route('token');
        $lien = preg_match('/^[A-Za-z0-9]{43}$/', $token)
            ? CotationLien::withoutGlobalScopes()->where('token_hash', LienSuivi::empreinte($token))->first()
            : null;

        if (! $lien) {
            return response()->json(['code' => 'introuvable', 'message' => "Ce lien n'existe pas. Vérifiez l'adresse ou contactez votre agence."], 404);
        }

        Tenant::set($lien->agency_id, false);
        try {
            $agence = Agency::find($lien->agency_id);
            if (! $agence || ! $agence->canAccessApp()) {
                return response()->json(['code' => 'indisponible', 'message' => "Cette proposition n'est pas disponible pour le moment."], 410);
            }
            $refus = fn (string $code, string $message) => response()->json([
                'code' => $code, 'message' => $message, 'agence' => collect(SuiviClient::agence($agence))->except('moyens')->all(),
            ], 410);
            if (! $lien->cotation || $lien->expireLe()->isPast()) {
                return $refus('expire', "Ce lien n'est plus actif. Contactez votre agence pour en recevoir un nouveau.");
            }
            // Repassée en brouillon : l'agence la retouche. Son aperçu, lui, reste ouvert.
            if ($lien->cotation->statut === 'brouillon' && ! $request->boolean('apercu')) {
                return $refus('brouillon', 'Votre agence met à jour cette proposition. Revenez dans un moment, ou contactez-la.');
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
