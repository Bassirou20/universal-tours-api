<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Rappels;
use App\Support\Tenant;

/**
 * Rappels avant les départs de l'agence courante (voir App\Services\Rappels).
 * Toute l'équipe les voit : ce sont les dossiers qu'elle traite déjà.
 */
class RappelController extends Controller
{
    public function index()
    {
        // Super-admin sans agence choisie : pas de liste mélangeant les agences
        if (Tenant::id() === null) {
            return response()->json(['rappels' => array_fill_keys([...Rappels::URGENTS, 'relancer'], []), 'regles' => Rappels::regles(), 'urgents' => 0]);
        }

        $rappels = Rappels::tout();

        // Le comptable n'ouvre pas les devis : pas de devis à relancer dans ses rappels
        if (auth()->user()?->isComptable()) {
            $rappels['cotations'] = [];
        }

        return response()->json([
            'rappels' => $rappels,
            'regles'  => Rappels::regles(),
            'urgents' => array_sum(array_map(fn ($k) => count($rappels[$k]), Rappels::URGENTS)),
        ]);
    }
}
