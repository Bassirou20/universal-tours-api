<?php

namespace App\Http\Middleware;

use App\Support\CookieConnexion;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Transforme le cookie de connexion en jeton, avant que Sanctum ne reconnaisse la personne. */
class LireCookieConnexion
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->bearerToken() && ($jeton = CookieConnexion::jeton($request))) {
            $request->headers->set('Authorization', 'Bearer ' . $jeton);
        }

        return $next($request);
    }
}
