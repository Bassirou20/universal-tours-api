<?php

namespace App\Support;

use App\Models\Agency;

/**
 * TVA au choix de l'agence : elle porte sur les frais de l'agence seulement (le billet,
 * l'hôtel ou le visa acheté reste hors TVA) et s'ajoute au prix saisi, qui est hors taxe.
 *
 * Le taux est figé sur la vente à sa création : changer le réglage ne touche jamais une
 * vente déjà enregistrée. Taux vide ou nul = vente sans TVA.
 */
class Tva
{
    /** Taux à appliquer à une nouvelle vente de l'agence, ou null si elle n'applique pas la TVA. */
    public static function tauxAgence(?int $agencyId): ?float
    {
        $a = $agencyId ? Agency::find($agencyId) : null;

        return $a && $a->tva_active && (float) $a->tva_taux > 0 ? (float) $a->tva_taux : null;
    }

    /** TVA due sur ces frais, arrondie au franc. */
    public static function sur(float $frais, $taux): float
    {
        $t = (float) ($taux ?? 0);

        return $t > 0 && $frais > 0 ? round($frais * $t / 100) : 0.0;
    }

    /** « 18 % », « 10,5 % » */
    public static function libelle($taux): string
    {
        return rtrim(rtrim(number_format((float) $taux, 2, ',', ''), '0'), ',') . ' %';
    }
}
