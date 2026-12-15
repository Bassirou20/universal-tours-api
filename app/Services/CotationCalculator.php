<?php

namespace App\Services;

/**
 * Calcul du prix de vente d'une cotation (méthode du fichier « DMC Costing »
 * d'Universal Tours, formules corrigées, étendue aux unités, aux enfants, aux
 * chambres individuelles et aux formules).
 *
 * Voyageurs : A adultes payants (dont I en chambre individuelle), E enfants payants,
 * G gratuités (des adultes qui voyagent sans payer). Payants P = A + E.
 *
 * Chaque ligne vaut « coût unitaire × quantité » (3 nuits, 2 jours…), converti en
 * XOF si elle est en euros, puis selon son type :
 *  - variable (par personne) : ce coût pour chaque voyageur ; l'enfant a son coût s'il
 *    est indiqué ; l'adulte seul, son coût « en individuelle » s'il est indiqué ;
 *  - chambre (de N personnes) : partagée, soit coût / N par personne ; l'adulte seul
 *    paie la chambre entière (ou son prix en individuelle) ; l'enfant, son coût s'il est
 *    indiqué, sinon sa part de chambre ;
 *  - véhicule (de N places) : autant de véhicules que nécessaire, frais partagés ;
 *  - fixe (le groupe) : frais partagés.
 *
 *  frais partagés = fixes + véhicules + frais de dossier + imprévus + coûts des gratuités,
 *                   divisés également entre les payants
 *  coût d'un adulte (chambre partagée), d'un adulte seul, d'un enfant = sa part de
 *                   coûts par personne + sa part des frais partagés
 *  gain             = % de ce coût, ou montant par payant, ou montant du groupe / payants
 *  prix             = (coût + gain) × (1 + commission %), arrondi au supérieur ;
 *                     le prix adulte peut être imposé par l'agent (le gain en découle)
 *  prix total       = adultes en chambre partagée × prix adulte + adultes seuls × leur
 *                     prix + enfants × prix enfant
 *
 * Sans enfant ni chambre individuelle, c'est exactement le calcul d'avant.
 * Avec deux formules ou plus, chacune a ses lignes (en plus des lignes communes, sans
 * formule) et son prix. Le même calcul existe côté écran (src/features/cotations/calcul.ts)
 * pour l'affichage en direct ; celui-ci fait foi (PDF, conversion, listes).
 */
class CotationCalculator
{
    /** Tailles de groupe de la simulation (comme la feuille « Synthèse »). */
    public const SIMULATION = [2, 4, 6, 10, 15, 20, 30, 40];

    /** Parité fixe du franc CFA : sert à convertir les lignes en euros sans taux saisi. */
    public const TAUX_EUR = 655.957;

    public const TYPES = ['variable', 'chambre', 'vehicule', 'fixe'];

    private const CATEGORIES = ['adulte', 'individuelle', 'enfant'];

    public static function compute(array $c, array $lignes): array
    {
        $adultes       = max(1, (int) ($c['pax_payants'] ?? 1));
        $enfants       = max(0, (int) ($c['enfants'] ?? 0));
        $gratuites     = max(0, (int) ($c['gratuites'] ?? 0));
        $individuelles = min($adultes, max(0, (int) ($c['individuelles'] ?? 0)));
        $taux          = (float) ($c['taux_eur'] ?? 0) > 0 ? (float) $c['taux_eur'] : self::TAUX_EUR;

        $lignes    = array_map(fn ($l) => self::ligne((array) $l, $taux), array_values($lignes));
        $formules  = self::formules($c);
        $plusieurs = count($formules) > 1;

        $resultats = [];
        foreach ($formules as $f) {
            // Lignes de la formule : les communes et les siennes (indices conservés)
            $siennes = array_filter($lignes, fn ($l) => ! $plusieurs || $l['formule'] === null || $l['formule'] === $f['cle']);

            $main = self::forPax($c, $siennes, $adultes, $enfants, $individuelles, $gratuites, $f['prix_impose']);
            // Montant de chaque ligne saisie, null si elle n'est pas de cette formule
            $main['montants'] = array_map(fn ($i) => $main['montants'][$i] ?? null, array_keys($lignes));

            $sizes = array_values(array_unique(array_merge(self::SIMULATION, [$adultes])));
            sort($sizes);
            $main['simulation'] = array_map(
                fn (int $n) => self::summary(self::forPax($c, $siennes, $n, $enfants, min($individuelles, $n), $gratuites, $f['prix_impose'])),
                $sizes
            );
            $resultats[] = ['cle' => $f['cle'], 'nom' => $f['nom']] + $main;
        }

        // Le prix « de la cotation » : la formule choisie par le client, sinon la première
        $choisie = $resultats[0];
        foreach ($resultats as $r) {
            if ($r['cle'] !== null && $r['cle'] === ($c['formule_choisie'] ?? null)) {
                $choisie = $r;
            }
        }

        return $choisie + ['formule' => $choisie['cle'], 'formules' => $plusieurs ? $resultats : []];
    }

    /** Ligne saisie → coûts en XOF, quantité comprise. */
    public static function ligne(array $l, float $taux): array
    {
        $k = strtoupper((string) ($l['devise'] ?? 'XOF')) === 'EUR' ? $taux : 1.0;
        $q = (float) ($l['quantite'] ?? 1);
        $opt = fn ($v) => $v === null || $v === '' ? null : (float) $v * $k * $q;
        $type = $l['type'] ?? 'variable';

        return [
            'type'         => in_array($type, self::TYPES, true) ? $type : 'variable',
            'capacite'     => max(0, (int) ($l['capacite'] ?? 0)),
            'montant'      => (float) ($l['cout_unitaire'] ?? 0) * $k * $q,
            'enfant'       => $opt($l['cout_enfant'] ?? null),
            'individuelle' => $opt($l['cout_individuelle'] ?? null),
            'formule'      => filled($l['formule'] ?? null) ? (string) $l['formule'] : null,
        ];
    }

    /** Formules : deux ou plus, sinon une seule, avec le prix imposé de la cotation. */
    public static function formules(array $c): array
    {
        $impose = fn ($v) => $v === null || $v === '' ? null : (float) $v;
        $liste = array_values(array_filter((array) ($c['formules'] ?? []), fn ($f) => is_array($f) && filled($f['cle'] ?? null)));
        if (count($liste) >= 2) {
            return array_map(fn ($f) => [
                'cle' => (string) $f['cle'], 'nom' => (string) ($f['nom'] ?? ''), 'prix_impose' => $impose($f['prix_impose'] ?? null),
            ], $liste);
        }

        return [['cle' => null, 'nom' => null, 'prix_impose' => $impose($c['prix_impose'] ?? null)]];
    }

    /** Montant d'une ligne pour tout le voyage (voyageurs et quantité compris), en XOF. */
    private static function montantLigne(array $l, int $adultes, int $enfants, int $individuelles, int $gratuites): float
    {
        $partagent = $adultes - $individuelles + $gratuites;
        $m = $l['montant'];
        $part = $m / max(1, $l['capacite'] ?: 2);

        return match ($l['type']) {
            'chambre'  => $part * $partagent + ($l['individuelle'] ?? $m) * $individuelles + ($l['enfant'] ?? $part) * $enfants,
            'vehicule' => $m * self::vehicules($l, $adultes + $enfants + $gratuites),
            'fixe'     => $m,
            default    => $m * $partagent + ($l['individuelle'] ?? $m) * $individuelles + ($l['enfant'] ?? $m) * $enfants,
        };
    }

    /** Véhicules nécessaires : capacité vide = un seul véhicule. */
    private static function vehicules(array $l, int $voyageurs): int
    {
        return $l['capacite'] > 0 ? max(1, (int) ceil($voyageurs / $l['capacite'])) : 1;
    }

    private static function forPax(array $c, array $lignes, int $adultes, int $enfants, int $individuelles, int $gratuites, ?float $impose): array
    {
        $tauxAffiche  = (float) ($c['taux_eur'] ?? self::TAUX_EUR); // 0 = pas d'affichage en euros
        $margePct     = (float) ($c['marge_pct'] ?? 0);
        $commPct      = (float) ($c['commission_pct'] ?? 0);
        $fraisDossier = (float) ($c['frais_dossier'] ?? 0);
        $imprevus     = (float) ($c['imprevus'] ?? 0);
        $arrondi      = max(0, (int) ($c['arrondi'] ?? 0));

        $voyageurs = $adultes + $enfants + $gratuites;
        $payants   = $adultes + $enfants;

        // Par personne : adulte en chambre partagée, enfant, supplément d'un adulte seul
        $pa = $pe = $ps = 0.0;
        $partageLignes = 0.0;
        $montants = [];
        foreach ($lignes as $i => $l) {
            $m = $l['montant'];
            switch ($l['type']) {
                case 'chambre':
                    $part = $m / max(1, $l['capacite'] ?: 2);
                    $pa += $part;
                    $pe += $l['enfant'] ?? $part;
                    $ps += ($l['individuelle'] ?? $m) - $part;
                    break;
                case 'vehicule':
                    $partageLignes += $m * self::vehicules($l, $voyageurs);
                    break;
                case 'fixe':
                    $partageLignes += $m;
                    break;
                default:
                    $pa += $m;
                    $pe += $l['enfant'] ?? $m;
                    $ps += ($l['individuelle'] ?? $m) - $m;
            }
            $montants[$i] = round(self::montantLigne($l, $adultes, $enfants, $individuelles, $gratuites), 2);
        }

        $coutPersonnes = $adultes * $pa + $enfants * $pe + $individuelles * $ps + $gratuites * $pa;
        $coutComplet   = $coutPersonnes + $partageLignes + $fraisDossier + $imprevus;
        // Frais partagés entre les payants, coûts des gratuités compris
        $part = ($partageLignes + $fraisDossier + $imprevus + $gratuites * $pa) / $payants;

        $cout   = ['adulte' => $pa + $part, 'individuelle' => $pa + $ps + $part, 'enfant' => $pe + $part];
        $nombre = ['adulte' => $adultes - $individuelles, 'individuelle' => $individuelles, 'enfant' => $enfants];

        $prix = [];
        $margeVisee = 0.0;
        foreach (self::CATEGORIES as $k) {
            $gain = match ($c['gain_mode'] ?? 'pct') {
                'personne' => (float) ($c['gain_montant'] ?? 0),
                'groupe'   => (float) ($c['gain_montant'] ?? 0) / $payants,
                default    => $cout[$k] * $margePct / 100,
            };
            $margeVisee += $nombre[$k] * $gain;
            $brut = round(($cout[$k] + $gain) * (1 + $commPct / 100), 6);
            $prix[$k] = $arrondi > 0 ? ceil($brut / $arrondi) * $arrondi : round($brut);
        }
        if ($impose !== null) {
            $prix['adulte'] = $impose; // prix choisi par l'agent : le gain en découle
        }

        $prixTotal = 0.0;
        foreach (self::CATEGORIES as $k) {
            $prixTotal += $nombre[$k] * $prix[$k];
        }
        $commission = $impose !== null
            ? $prixTotal * $commPct / (100 + $commPct)
            : ($coutComplet + $margeVisee) * $commPct / 100;
        $benefice = $prixTotal - $coutComplet - $commission;

        return [
            'pax_payants'             => $adultes,
            'enfants'                 => $enfants,
            'individuelles'           => $individuelles,
            'gratuites'               => $gratuites,
            'voyageurs'               => $voyageurs,
            'payants'                 => $payants,
            'variable_par_voyageur'   => round($pa, 2),
            'fixe_lignes'             => round($partageLignes, 2),
            'cout_variable'           => round($coutPersonnes, 2),
            'cout_fixe'               => round($partageLignes + $fraisDossier, 2),
            'imprevus'                => round($imprevus, 2),
            'lignes_total'            => round($coutPersonnes + $partageLignes, 2),
            'cout_complet'            => round($coutComplet, 2),
            'cout_par_pax'            => round($coutComplet / $payants, 2),
            'marge'                   => round($impose !== null ? $benefice : $margeVisee, 2),
            'commission'              => round($commission, 2),
            'prix_par_pax'            => (float) $prix['adulte'],
            'prix_enfant'             => (float) $prix['enfant'],
            'prix_individuelle'       => (float) $prix['individuelle'],
            'supplement_individuelle' => (float) ($prix['individuelle'] - $prix['adulte']),
            'prix_total'              => (float) $prixTotal,
            'prix_par_pax_eur'        => $tauxAffiche > 0 ? round($prix['adulte'] / $tauxAffiche, 2) : 0.0,
            'prix_total_eur'          => $tauxAffiche > 0 ? round($prixTotal / $tauxAffiche, 2) : 0.0,
            'benefice'                => round($benefice, 2),
            'marge_reelle_pct'        => $prixTotal > 0 ? round($benefice / $prixTotal * 100, 2) : 0.0,
            'montants'                => $montants,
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
