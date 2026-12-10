<?php

namespace App\Services;

/**
 * Calcul du prix de vente d'une cotation (méthode du fichier
 * « DMC Costing » d'Universal Tours, formules corrigées).
 *
 *  voyageurs        = participants payants + gratuités
 *  coût variable    = Σ(lignes variables : coût unitaire × quantité) × voyageurs
 *  coût fixe        = Σ(lignes fixes : coût unitaire × quantité) + frais de dossier
 *  coût complet     = coût variable + coût fixe + imprévus (montant fixe)
 *  gain             = coût complet × marge %, ou montant par payant, ou montant du groupe
 *  commission       = (coût complet + gain) × commission %
 *  prix / payant    = (coût complet + gain + commission) / payants, arrondi au supérieur,
 *                     ou prix imposé par l'agent (le gain en découle)
 *  prix total       = prix / payant × payants
 *
 * Les gratuités voyagent (coûts variables) mais ne paient pas.
 * Le même calcul existe côté frontend (src/features/cotations/calcul.ts) pour
 * l'affichage en direct ; celui-ci fait foi (PDF, conversion, listes).
 */
class CotationCalculator
{
    /** Tailles de groupe de la simulation (comme la feuille « Synthèse »). */
    public const SIMULATION = [2, 4, 6, 10, 15, 20, 30, 40];

    public static function compute(array $c, array $lignes): array
    {
        $pax       = max(1, (int) ($c['pax_payants'] ?? 1));
        $gratuites = max(0, (int) ($c['gratuites'] ?? 0));

        $variableParVoyageur = 0.0;
        $fixeLignes          = 0.0;
        foreach ($lignes as $l) {
            $montant = (float) ($l['cout_unitaire'] ?? 0) * (float) ($l['quantite'] ?? 1);
            if (($l['type'] ?? 'variable') === 'fixe') {
                $fixeLignes += $montant;
            } else {
                $variableParVoyageur += $montant;
            }
        }

        $main = self::forPax($c, $pax, $gratuites, $variableParVoyageur, $fixeLignes);

        $sizes = array_values(array_unique(array_merge(self::SIMULATION, [$pax])));
        sort($sizes);
        $simulation = array_map(
            fn (int $n) => self::summary(self::forPax($c, $n, $gratuites, $variableParVoyageur, $fixeLignes)),
            $sizes
        );

        return $main + [
            'variable_par_voyageur' => round($variableParVoyageur, 2),
            'fixe_lignes'           => round($fixeLignes, 2),
            'simulation'            => $simulation,
        ];
    }

    private static function forPax(array $c, int $pax, int $gratuites, float $variableParVoyageur, float $fixeLignes): array
    {
        $taux        = (float) ($c['taux_eur'] ?? 655.957); // 0 = pas d'affichage en euros
        $margePct    = (float) ($c['marge_pct'] ?? 0);
        $commPct     = (float) ($c['commission_pct'] ?? 0);
        $fraisDossier = (float) ($c['frais_dossier'] ?? 0);
        $imprevus    = (float) ($c['imprevus'] ?? 0);
        $arrondi     = max(0, (int) ($c['arrondi'] ?? 0));

        $voyageurs     = $pax + $gratuites;
        $coutVariable  = $variableParVoyageur * $voyageurs;
        $coutFixe      = $fixeLignes + $fraisDossier;
        $coutComplet   = $coutVariable + $coutFixe + $imprevus;
        $marge         = match ($c['gain_mode'] ?? 'pct') {
            'personne' => (float) ($c['gain_montant'] ?? 0) * $pax,
            'groupe'   => (float) ($c['gain_montant'] ?? 0),
            default    => $coutComplet * $margePct / 100,
        };
        $commission    = ($coutComplet + $marge) * $commPct / 100;
        $prixBrut      = $coutComplet + $marge + $commission;

        $impose = isset($c['prix_impose']) && $c['prix_impose'] !== '' ? (float) $c['prix_impose'] : null;
        if ($impose !== null) {
            // Prix choisi par l'agent : la commission et le gain en découlent
            $prixParPax = $impose;
            $prixTotal  = $prixParPax * $pax;
            $commission = $prixTotal * $commPct / (100 + $commPct);
            $marge      = $prixTotal - $coutComplet - $commission;
        } else {
            $parPaxBrut = $prixBrut / $pax;
            $prixParPax = $arrondi > 0 ? ceil(round($parPaxBrut, 6) / $arrondi) * $arrondi : round($parPaxBrut);
            $prixTotal  = $prixParPax * $pax;
        }
        $benefice   = $prixTotal - $coutComplet - $commission;

        return [
            'pax_payants'       => $pax,
            'gratuites'         => $gratuites,
            'voyageurs'         => $voyageurs,
            'cout_variable'     => round($coutVariable, 2),
            'cout_fixe'         => round($coutFixe, 2),
            'imprevus'          => round($imprevus, 2),
            'cout_complet'      => round($coutComplet, 2),
            'cout_par_pax'      => round($coutComplet / $pax, 2),
            'marge'             => round($marge, 2),
            'commission'        => round($commission, 2),
            'prix_par_pax'      => (float) $prixParPax,
            'prix_total'        => (float) $prixTotal,
            'prix_par_pax_eur'  => $taux > 0 ? round($prixParPax / $taux, 2) : 0.0,
            'prix_total_eur'    => $taux > 0 ? round($prixTotal / $taux, 2) : 0.0,
            'benefice'          => round($benefice, 2),
            'marge_reelle_pct'  => $prixTotal > 0 ? round($benefice / $prixTotal * 100, 2) : 0.0,
        ];
    }

    private static function summary(array $r): array
    {
        return array_intersect_key($r, array_flip([
            'pax_payants', 'voyageurs', 'cout_par_pax', 'prix_par_pax', 'prix_par_pax_eur',
            'prix_total', 'benefice', 'marge_reelle_pct',
        ]));
    }
}
