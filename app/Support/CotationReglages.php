<?php

namespace App\Support;

use App\Models\Agency;
use Illuminate\Validation\Rule;

/**
 * Réglages de cotation d'une agence. Ils servent de point de départ à chaque
 * NOUVELLE cotation ; une cotation enregistrée garde ses propres valeurs.
 * Une option désactivée n'apparaît pas à l'écran et vaut 0.
 */
class CotationReglages
{
    public const MODES = ['pct', 'personne', 'groupe'];
    public const OPTIONS = ['frais_dossier', 'imprevus', 'commission', 'gratuites', 'arrondi', 'euros', 'enfants', 'individuelles'];

    /** Nouvelle agence : la version simple. */
    public const DEFAUT = [
        'gain_mode'      => 'pct',
        'gain_valeur'    => 0,
        'options'        => ['frais_dossier' => false, 'imprevus' => false, 'commission' => false, 'gratuites' => false, 'arrondi' => true, 'euros' => false, 'enfants' => true, 'individuelles' => true],
        'frais_dossier'  => 0,
        'imprevus'       => 0,
        'commission_pct' => 0,
        'arrondi'        => 500,
        'taux_eur'       => 655.957,
        'validite_jours' => null,
        'conditions'     => null,
    ];

    /** Méthode du fichier Excel d'Universal Tours (agences qui chiffraient avant ces réglages). */
    public const HISTORIQUES = [
        'gain_mode'      => 'pct',
        'gain_valeur'    => 18,
        'options'        => ['frais_dossier' => true, 'imprevus' => true, 'commission' => true, 'gratuites' => true, 'arrondi' => true, 'euros' => true, 'enfants' => true, 'individuelles' => true],
        'frais_dossier'  => 75000,
        'imprevus'       => 50000,
        'commission_pct' => 0,
        'arrondi'        => 5000,
        'taux_eur'       => 655.957,
        'validite_jours' => null,
        'conditions'     => null,
    ];

    public static function pour(?Agency $agence): array
    {
        $r = (array) ($agence?->cotation_reglages ?? []);
        $out = array_merge(self::DEFAUT, array_intersect_key($r, self::DEFAUT));
        $out['options'] = array_merge(self::DEFAUT['options'], array_intersect_key((array) ($r['options'] ?? []), self::DEFAUT['options']));
        foreach ($out['options'] as $k => $v) {
            $out['options'][$k] = (bool) $v;
        }
        foreach (['gain_valeur', 'frais_dossier', 'imprevus', 'commission_pct', 'taux_eur'] as $k) {
            $out[$k] = (float) $out[$k];
        }
        $out['arrondi'] = (int) $out['arrondi'];
        $out['validite_jours'] = $out['validite_jours'] ? (int) $out['validite_jours'] : null;

        return $out;
    }

    /** Paramètres de départ d'une nouvelle cotation. */
    public static function parametres(?Agency $agence): array
    {
        $r = self::pour($agence);
        $o = $r['options'];

        return [
            'gain_mode'      => $r['gain_mode'],
            'marge_pct'      => $r['gain_mode'] === 'pct' ? $r['gain_valeur'] : 0,
            'gain_montant'   => $r['gain_mode'] === 'pct' ? 0 : $r['gain_valeur'],
            'frais_dossier'  => $o['frais_dossier'] ? $r['frais_dossier'] : 0,
            'imprevus'       => $o['imprevus'] ? $r['imprevus'] : 0,
            'commission_pct' => $o['commission'] ? $r['commission_pct'] : 0,
            'arrondi'        => $o['arrondi'] ? $r['arrondi'] : 0,
            'taux_eur'       => $o['euros'] ? $r['taux_eur'] : 0,
        ];
    }

    public static function regles(string $p = 'cotation_reglages'): array
    {
        $regles = [
            $p                    => ['sometimes', 'array'],
            "{$p}.gain_mode"      => ["required_with:{$p}", Rule::in(self::MODES)],
            "{$p}.gain_valeur"    => ["required_with:{$p}", 'numeric', 'min:0', 'max:999999999'],
            "{$p}.options"        => ['sometimes', 'array'],
            "{$p}.frais_dossier"  => ['sometimes', 'numeric', 'min:0', 'max:999999999'],
            "{$p}.imprevus"       => ['sometimes', 'numeric', 'min:0', 'max:999999999'],
            "{$p}.commission_pct" => ['sometimes', 'numeric', 'min:0', 'max:100'],
            "{$p}.arrondi"        => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            "{$p}.taux_eur"       => ['sometimes', 'numeric', 'min:1', 'max:100000'],
            "{$p}.validite_jours" => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            "{$p}.conditions"     => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
        foreach (self::OPTIONS as $o) {
            $regles["{$p}.options.{$o}"] = ['sometimes', 'boolean'];
        }

        return $regles;
    }
}
