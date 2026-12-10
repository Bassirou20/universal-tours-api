<?php

namespace App\Services;

use App\Models\Client;
use App\Support\ClientFilters;

/**
 * L'identité d'un client se saisit une fois : elle est proposée dans ses visas et ses
 * inscriptions, et complétée depuis eux. Une valeur déjà saisie n'est jamais remplacée.
 */
class ClientIdentite
{
    private const CHAMPS = ['date_naissance', 'passeport_numero', 'passeport_expiration', 'telephone'];

    public static function estLui(?Client $c, ?string $prenom, ?string $nom): bool
    {
        $cle = $c ? ClientFilters::cleNom($c->prenom, $c->nom) : null;

        return $cle !== null && $cle === ClientFilters::cleNom($prenom, $nom);
    }

    /** Ajoute aux données d'un voyageur ou demandeur ce que la fiche du client sait déjà. */
    public static function proposer(?Client $c, array $d): array
    {
        if (! self::estLui($c, $d['prenom'] ?? null, $d['nom'] ?? null)) {
            return $d;
        }
        foreach (self::CHAMPS as $k) {
            if (blank($d[$k] ?? null) && filled($c->{$k})) {
                $d[$k] = in_array($k, ['date_naissance', 'passeport_expiration'], true) ? $c->{$k}->toDateString() : $c->{$k};
            }
        }

        return $d;
    }

    /** Complète la fiche du client avec ce qui vient d'être saisi dans un dossier. */
    public static function completer(?Client $c, array $d): void
    {
        if (! self::estLui($c, $d['prenom'] ?? null, $d['nom'] ?? null)) {
            return;
        }
        $neuf = [];
        foreach (self::CHAMPS as $k) {
            if (blank($c->{$k}) && filled($d[$k] ?? null)) {
                $neuf[$k] = $d[$k];
            }
        }
        if ($neuf) {
            $c->update($neuf);
        }
    }
}
