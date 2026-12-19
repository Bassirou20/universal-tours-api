<?php

namespace App\Support;

/** Lignes CSV sans formule cachée : un nom saisi « =HYPERLINK(…) » reste du texte à l'ouverture dans Excel. */
class Csv
{
    public static function ligne(array $valeurs): array
    {
        return array_map(self::sur(...), $valeurs);
    }

    public static function sur(mixed $v): mixed
    {
        // Un numéro « +221 77 000 00 00 » ou un montant négatif ne peut rien exécuter
        return is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) && ! preg_match('/^[+-]?[\d\s().,-]+$/', $v) ? "'" . $v : $v;
    }
}
