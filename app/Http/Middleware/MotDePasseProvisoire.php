<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mot de passe provisoire : connu de la personne qui l'a transmis, il n'ouvre que la page
 * où le remplacer. Les données de l'agence restent fermées jusque-là.
 */
class MotDePasseProvisoire
{
    private const PERMIS = ['api/me', 'api/me/sessions', 'api/logout', 'api/password/change', 'api/agency/me', 'api/session/cookie'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->must_change_password || $request->is(self::PERMIS)) {
            return $next($request);
        }

        return response()->json(['code' => 'mot_de_passe_provisoire', 'message' => 'Choisissez votre mot de passe pour continuer : celui que vous avez reçu est provisoire.'], 403);
    }
}
