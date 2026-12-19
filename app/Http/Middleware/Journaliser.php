<?php

namespace App\Http\Middleware;

use App\Models\ActivityLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Note dans le journal de l'agence qui a téléchargé une liste complète. Usage : journal:Liste des clients */
class Journaliser
{
    public function handle(Request $request, Closure $next, string $quoi): Response
    {
        $r = $next($request);
        if ($r->isSuccessful()) {
            ActivityLog::record('export', "Export : {$quoi}");
        }

        return $r;
    }
}
