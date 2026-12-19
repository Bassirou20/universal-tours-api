<?php

namespace App\Support;

use App\Models\Agency;

/**
 * Tâches créées automatiquement : celles que l'agence veut, et leur délai en jours.
 * Le délai se compte après l'événement, sauf pour le carnet (avant le départ).
 */
class TacheReglages
{
    public const DEFAUT = [
        'cotation_a_envoyer' => ['actif' => false, 'jours' => 2], // après la création
        'relance_cotation'   => ['actif' => true,  'jours' => 3], // après l'envoi
        'cotation_acceptee'  => ['actif' => true,  'jours' => 0], // après l'accord en ligne
        'cotation_question'  => ['actif' => true,  'jours' => 0], // après la question
        'carnet_voyage'      => ['actif' => true,  'jours' => 7], // avant le départ
        'retour_voyage'      => ['actif' => false, 'jours' => 2], // après le retour
    ];

    public static function pour(?Agency $a): array
    {
        $r = (array) ($a?->tache_reglages ?? []);
        $out = [];
        foreach (self::DEFAUT as $type => $d) {
            $x = (array) ($r[$type] ?? []);
            $out[$type] = ['actif' => (bool) ($x['actif'] ?? $d['actif']), 'jours' => max(0, min(60, (int) ($x['jours'] ?? $d['jours'])))];
        }

        return $out;
    }

    public static function regles(string $p = 'tache_reglages'): array
    {
        $regles = [$p => ['sometimes', 'array']];
        foreach (array_keys(self::DEFAUT) as $type) {
            $regles["{$p}.{$type}"] = ['sometimes', 'array'];
            $regles["{$p}.{$type}.actif"] = ['sometimes', 'boolean'];
            $regles["{$p}.{$type}.jours"] = ['sometimes', 'integer', 'min:0', 'max:60'];
        }

        return $regles;
    }
}
