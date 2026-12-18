<?php

namespace App\Support;

use App\Models\Agency;

/**
 * Cachet rond au nom de l'agence, posé sur ses reçus tant qu'elle n'a pas enregistré
 * la photo du sien (Paramètres de l'agence). Le nom suit le haut de l'anneau, l'adresse
 * le bas, le téléphone est au centre. Aucune signature n'est imitée.
 *
 * Dessiné avec GD : DomPDF ne sait pas écrire un texte en cercle.
 */
final class CachetRond
{
    private const COTE = 520;
    /** Dessiné deux fois plus grand puis réduit : des traits nets. */
    private const ECHELLE = 2;
    private const ENCRE = [31, 78, 168];

    /** Image prête pour une balise <img>, ou null si le serveur ne sait pas la dessiner. */
    public static function image(Agency $agency): ?string
    {
        $police = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');
        if (! function_exists('imagettftext') || ! is_file($police) || blank($agency->name)) {
            return null;
        }
        $t = self::COTE * self::ECHELLE;
        $c = $t / 2;
        $img = imagecreatetruecolor($t, $t);
        imagealphablending($img, false);
        $vide = imagecolorallocatealpha($img, ...[...self::ENCRE, 127]);
        $encre = imagecolorallocate($img, ...self::ENCRE);
        imagefill($img, 0, 0, $vide);
        // Trois cercles, de l'extérieur vers l'intérieur : un disque d'encre, puis un disque vide
        foreach ([[0.492, 0.478], [0.457, 0.452], [0.308, 0.302]] as $anneau) {
            foreach ([$encre, $vide] as $k => $couleur) {
                imagefilledellipse($img, (int) $c, (int) $c, (int) ($anneau[$k] * 2 * $t), (int) ($anneau[$k] * 2 * $t), $couleur);
            }
        }
        imagealphablending($img, true);

        $adresse = trim((string) $agency->address);
        $milieu = $t * 0.38; // au milieu de l'anneau
        self::arc($img, $police, $encre, mb_strtoupper($agency->name), $c, $milieu, $t * 0.066, $adresse !== '' ? 190 : 290, true);
        if ($adresse !== '') {
            self::arc($img, $police, $encre, mb_strtoupper($adresse), $c, $milieu, $t * 0.042, 125, false);
            foreach ([-1, 1] as $cote) {
                self::etoile($img, $c + $cote * $milieu * cos(deg2rad(21)), $c + $milieu * sin(deg2rad(21)), $t * 0.02, $encre);
            }
        } else {
            self::etoile($img, $c, $c + $milieu, $t * 0.026, $encre);
        }
        self::centre($img, $police, $encre, self::lignesDuCentre($agency), $c, $t * 0.5, $t);

        $finale = imagecreatetruecolor(self::COTE, self::COTE);
        imagealphablending($finale, false);
        imagesavealpha($finale, true);
        imagecopyresampled($finale, $img, 0, 0, 0, 0, self::COTE, self::COTE, $t, $t);
        ob_start();
        imagepng($finale, null, 6);

        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }

    /** @return array<int, string> */
    private static function lignesDuCentre(Agency $agency): array
    {
        $tel = array_values(array_filter(array_map('trim', preg_split('#[/,;]#', (string) $agency->phone) ?: [])));

        return $tel ? ['TÉL', ...array_slice($tel, 0, 3)] : [mb_strtoupper((string) ($agency->ref_prefix ?: mb_substr($agency->name, 0, 3)))];
    }

    /** Écrit un texte sur l'arc du haut (lisible de l'extérieur) ou du bas (lisible de l'intérieur). */
    private static function arc(\GdImage $img, string $police, int $couleur, string $texte, float $c, float $rayon, float $taille, float $ouvertureMax, bool $haut): void
    {
        $lettres = mb_str_split($texte);
        $angles = fn (float $t) => array_map(fn ($l) => rad2deg((self::largeur($police, $t, $l) + $t * 0.14) / $rayon), $lettres);
        $a = $angles($taille);
        if (array_sum($a) > $ouvertureMax) {
            $taille *= $ouvertureMax / array_sum($a);
            $a = $angles($taille);
        }
        $sens = $haut ? 1 : -1;
        $angle = ($haut ? -90 : 90) - $sens * array_sum($a) / 2;
        // La ligne de base est décalée d'une demi-hauteur : le texte est centré dans l'anneau
        $base = $rayon + ($haut ? -1 : 1) * $taille * 0.5;
        foreach ($lettres as $i => $lettre) {
            $au = deg2rad($angle + $sens * $a[$i] / 2);
            $rotation = $haut ? -rad2deg($au) - 90 : 90 - rad2deg($au);
            $demi = self::largeur($police, $taille, $lettre) / 2;
            $x = $c + $base * cos($au) - $demi * cos(deg2rad($rotation));
            $y = $c + $base * sin($au) + $demi * sin(deg2rad($rotation));
            imagettftext($img, $taille * 0.75, $rotation, (int) round($x), (int) round($y), $couleur, $police, $lettre);
            $angle += $sens * $a[$i];
        }
    }

    private static function centre(\GdImage $img, string $police, int $couleur, array $lignes, float $cx, float $cy, float $t): void
    {
        $taille = $t * (count($lignes) > 1 ? 0.052 : 0.11);
        $large = max(array_map(fn ($l) => self::largeur($police, $taille, $l), $lignes));
        $taille *= min(1, $t * 0.5 / $large);
        $pas = $taille * 1.45;
        $y = $cy - (count($lignes) - 1) * $pas / 2 + $taille * 0.36;
        foreach ($lignes as $l) {
            imagettftext($img, $taille * 0.75, 0, (int) round($cx - self::largeur($police, $taille, $l) / 2), (int) round($y), $couleur, $police, $l);
            $y += $pas;
        }
    }

    private static function etoile(\GdImage $img, float $x, float $y, float $rayon, int $couleur): void
    {
        $points = [];
        for ($i = 0; $i < 10; $i++) {
            $r = $i % 2 ? $rayon * 0.42 : $rayon;
            array_push($points, (int) round($x + $r * sin($i * M_PI / 5)), (int) round($y - $r * cos($i * M_PI / 5)));
        }
        imagefilledpolygon($img, $points, $couleur);
    }

    /** Avance d'un texte, en pixels (une espace a aussi une largeur). */
    private static function largeur(string $police, float $taille, string $texte): float
    {
        $boite = fn (string $s) => (function ($b) { return $b[2] - $b[0]; })(imagettfbbox($taille * 0.75, 0, $police, $s));

        return max(1, $boite('H' . $texte . 'H') - $boite('HH'));
    }
}
