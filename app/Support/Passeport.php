<?php

namespace App\Support;

use App\Services\Rappels;
use Carbon\Carbon;

/** Passeport d'un voyageur au regard de son voyage (même règle que les rappels : 6 mois après le retour). */
final class Passeport
{
    public const VALIDE = 'valide';
    public const A_VERIFIER = 'a_verifier';   // numéro ou date de fin pas saisis
    public const TROP_COURT = 'trop_court';   // se termine moins de 6 mois après le retour
    public const MANQUANT = 'manquant';

    public static function etat(?string $numero, $expiration, $depart, $retour = null): string
    {
        $fin = $expiration ? Carbon::parse($expiration)->toDateString() : null;
        $voyage = $retour ?? $depart;
        if ($fin && $voyage && $fin < Carbon::parse($voyage)->addMonthsNoOverflow(Rappels::MOIS_VALIDITE)->toDateString()) {
            return self::TROP_COURT;
        }
        $numero = filled($numero);

        return match (true) {
            $numero && $fin   => self::VALIDE,
            $numero || $fin   => self::A_VERIFIER,
            default           => self::MANQUANT,
        };
    }
}
