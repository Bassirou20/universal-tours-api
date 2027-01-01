<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Profil Comptable (2026-12-22) : il gère l'argent de l'agence (factures, paiements, avoirs,
 * dépenses, fournisseurs) et consulte le reste sans le modifier. Les devis restent à l'équipe
 * commerciale. Liste blanche : ce qui n'y est pas est refusé, sauf la simple lecture.
 */
class ProfilComptable
{
    /** Ce que le comptable peut modifier : l'argent, ses tâches et son propre compte. */
    private const PERMIS = [
        'factures', 'factures/*', 'paiements/*', 'avoirs', 'avoirs/*', 'depenses', 'depenses/*', 'fournisseurs', 'fournisseurs/*',
        'reservations/{reservation}/encaisser', 'reservations/{reservation}/factures',
        // Pénalité facturée au client, et son annulation
        'reservations/{reservation}/penalize', 'penalites/*',
        // Prix d'achat d'une vente (jamais son prix de vente), clôture d'un mois
        'reservations/{reservation}/prix-achat', 'demandes-visa/{demande}/prix-achat', 'clotures', 'clotures/*',
        'demandes-visa/{demande}/encaisser', 'inscriptions/{inscription}/encaisser',
        'dossiers/{dossier}/facture',
        // Envoyer au client sa facture ou son reçu
        'clients/{client}/email',
        'taches', 'taches/*', 'notifications/*',
        'logout', 'refresh', 'session/cookie', 'password/change', 'profile', 'me/*', 'email/resend-verification',
        'double-verification', 'double-verification/*',
    ];

    /** Fermé au comptable, même en lecture. */
    private const FERMES = ['cotations', 'cotations/*'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->role !== User::ROLE_COMPTABLE) {
            return $next($request);
        }

        $uri = Str::after((string) $request->route()?->uri(), 'api/');
        if (Str::is(self::FERMES, $uri)) {
            return response()->json(['message' => "Les devis sont préparés par l'équipe commerciale : votre profil Comptable n'y a pas accès."], 403);
        }
        if (! $request->isMethodSafe() && ! Str::is(self::PERMIS, $uri)) {
            return response()->json(['message' => 'Votre profil Comptable consulte cette fiche sans la modifier. Demandez la modification à un agent ou à un responsable.'], 403);
        }

        return $next($request);
    }
}
