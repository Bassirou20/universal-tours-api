<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Le membre qui a créé une fiche, sous la même forme partout :
 * { id, prenom, nom, photo_url }, ou null quand on ne le sait pas.
 * Ni email ni rôle : juste de quoi l'afficher.
 */
final class Createur
{
    public static function de(Model $m): ?array
    {
        if (! method_exists($m, 'createur')) {
            return null;
        }
        $m->loadMissing($m::AVEC_CREATEUR);
        $u = $m->createur;

        return $u ? ['id' => $u->id, 'prenom' => $u->prenom, 'nom' => $u->nom, 'photo_url' => $u->photo_url] : null;
    }
}
