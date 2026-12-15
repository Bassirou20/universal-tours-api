<?php

namespace App\Support;

/**
 * Montant en toutes lettres, en français (orthographe traditionnelle : « vingt et un »,
 * « quatre-vingts », « deux cents millions »), pour « Arrêtée la présente facture à la somme de ».
 * Écrit sans l'extension intl, absente du serveur.
 */
class MontantEnLettres
{
    private const UNITES = ['', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix', 'onze', 'douze',
        'treize', 'quatorze', 'quinze', 'seize', 'dix-sept', 'dix-huit', 'dix-neuf'];

    private const DIZAINES = [2 => 'vingt', 3 => 'trente', 4 => 'quarante', 5 => 'cinquante', 6 => 'soixante'];

    /** « un million quatre cent soixante-sept mille francs CFA » */
    public static function somme(float $montant, ?string $devise = 'XOF'): string
    {
        $unite = match (strtoupper((string) $devise)) {
            '', 'XOF', 'XAF', 'FCFA', 'CFA' => 'francs CFA',
            'EUR' => 'euros',
            'USD' => 'dollars',
            default => strtoupper((string) $devise),
        };

        return self::nombre((int) round(abs($montant))) . ' ' . $unite;
    }

    public static function nombre(int $n): string
    {
        if ($n === 0) {
            return 'zéro';
        }
        $parts = [];
        foreach ([[1000000000, 'milliard'], [1000000, 'million']] as [$valeur, $mot]) {
            if ($n >= $valeur) {
                $q = intdiv($n, $valeur);
                $n %= $valeur;
                $parts[] = self::centaines($q, true) . ' ' . $mot . ($q > 1 ? 's' : '');
            }
        }
        if ($n >= 1000) {
            $q = intdiv($n, 1000);
            $n %= 1000;
            // « mille » est invariable et ne prend pas « un » devant
            $parts[] = ($q > 1 ? self::centaines($q, false) . ' ' : '') . 'mille';
        }
        if ($n) {
            $parts[] = self::centaines($n, true);
        }

        return implode(' ', $parts);
    }

    /** 1 à 999 ; $final : rien ne suit, « cents » et « quatre-vingts » prennent alors un s. */
    private static function centaines(int $x, bool $final): string
    {
        $c = intdiv($x, 100);
        $r = $x % 100;
        $s = '';
        if ($c) {
            $s = ($c > 1 ? self::dizaines($c, false) . ' ' : '') . 'cent' . ($c > 1 && ! $r && $final ? 's' : '');
        }
        if ($r) {
            $s .= ($s ? ' ' : '') . self::dizaines($r, $final);
        }

        return $s;
    }

    private static function dizaines(int $x, bool $final): string
    {
        if ($x < 20) {
            return self::UNITES[$x];
        }
        $d = intdiv($x, 10);
        $u = $x % 10;
        if ($d === 7) {
            return 'soixante' . ($u === 1 ? ' et ' : '-') . self::UNITES[$u + 10];
        }
        if ($d === 9) {
            return 'quatre-vingt-' . self::UNITES[$u + 10];
        }
        if ($d === 8) {
            return 'quatre-vingt' . ($u ? '-' . self::UNITES[$u] : ($final ? 's' : ''));
        }

        return self::DIZAINES[$d] . ($u === 1 ? ' et un' : ($u ? '-' . self::UNITES[$u] : ''));
    }
}
