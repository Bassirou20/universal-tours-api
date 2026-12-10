<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Prépare la photo du cachet et de la signature de l'agence pour les PDF.
 *
 * L'agence prend en photo (ou scanne) son cachet signé sur une feuille blanche.
 * On en fait un PNG transparent :
 *   1. l'image est remise à l'endroit (photos de téléphone) et réduite ;
 *   2. le papier devient transparent. Sa teinte est mesurée sur les bords de
 *      l'image : une feuille un peu grise ou mal éclairée part aussi ;
 *   3. l'image est recadrée au plus près de l'encre.
 */
final class CachetImage
{
    /** Plus grand côté gardé, en pixels (environ 4 cm sur le PDF : largement assez net). */
    private const TAILLE_MAX = 700;

    /** Marge laissée autour de l'encre après recadrage, en pixels. */
    private const MARGE = 8;

    /**
     * @return string le PNG prêt à poser sur les documents
     * @throws InvalidArgumentException image illisible, ou sans cachet visible
     */
    public static function preparer(string $chemin): string
    {
        self::assezDeMemoire();

        $donnees = @file_get_contents($chemin);
        $img = $donnees !== false ? @imagecreatefromstring($donnees) : false;
        if (! $img) {
            throw new InvalidArgumentException("L'image n'a pas pu être lue. Essayez une photo en PNG ou JPG.");
        }
        if (! imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }

        $img = self::redresser($img, $chemin, $donnees);
        $img = self::reduire($img);
        self::retirerLePapier($img);
        $img = self::recadrer($img);

        ob_start();
        imagepng($img, null, 9);
        $png = (string) ob_get_clean();

        return $png;
    }

    /** Une photo de téléphone (12 Mpx) décodée prend près de 50 Mo. */
    private static function assezDeMemoire(): void
    {
        $limite = ini_get('memory_limit');
        if ($limite === false || $limite === '-1') {
            return;
        }
        $octets = (int) $limite;
        $unite = strtolower(substr(trim($limite), -1));
        $octets *= match ($unite) { 'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1 };
        if ($octets < 256 * 1024 ** 2) {
            @ini_set('memory_limit', '256M');
        }
    }

    /** Les photos JPEG de téléphone indiquent leur sens dans les données EXIF. */
    private static function redresser(\GdImage $img, string $chemin, string $donnees): \GdImage
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($donnees, "\xFF\xD8")) {
            return $img;
        }
        $exif = @exif_read_data($chemin);
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => 270, // imagerotate tourne dans le sens inverse des aiguilles d'une montre
            8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $img;
        }
        $tournee = imagerotate($img, $angle, 0);
        if ($tournee === false) {
            return $img;
        }

        return $tournee;
    }

    private static function reduire(\GdImage $img): \GdImage
    {
        $l = imagesx($img);
        $h = imagesy($img);
        $plusGrand = max($l, $h);
        if ($plusGrand <= self::TAILLE_MAX) {
            return $img;
        }
        $ratio = self::TAILLE_MAX / $plusGrand;
        $nl = max(1, (int) round($l * $ratio));
        $nh = max(1, (int) round($h * $ratio));

        $petite = self::toileTransparente($nl, $nh);
        imagecopyresampled($petite, $img, 0, 0, 0, 0, $nl, $nh, $l, $h);

        return $petite;
    }

    /**
     * Le papier devient transparent, l'encre reste.
     *
     * « Clarté » d'un pixel = son canal le plus sombre : le papier blanc ou gris
     * l'a haut, l'encre (bleue, violette, rouge, noire) l'a bas. Entre les deux,
     * le pixel devient en partie transparent et sa couleur est « dé-mélangée »
     * du papier, pour éviter un liseré gris autour des traits.
     */
    private static function retirerLePapier(\GdImage $img): void
    {
        $l = imagesx($img);
        $h = imagesy($img);
        $papier = self::clarteDuPapier($img, $l, $h);
        $haut = max(140, min(235, $papier - 12)); // au-dessus : papier
        $bas = $haut - 50;                         // en dessous : encre

        imagealphablending($img, false);
        imagesavealpha($img, true);

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $l; $x++) {
                $c = imagecolorat($img, $x, $y);
                $a = ($c >> 24) & 0x7F;
                if ($a === 127) {
                    continue;
                }
                $r = ($c >> 16) & 0xFF;
                $g = ($c >> 8) & 0xFF;
                $b = $c & 0xFF;
                $clarte = min($r, $g, $b);

                if ($clarte >= $haut) {
                    imagesetpixel($img, $x, $y, 0x7F000000);
                    continue;
                }
                if ($clarte <= $bas) {
                    continue;
                }

                // Opacité de l'encre : 1 au seuil bas, 0 au seuil haut
                $op = ($haut - $clarte) / ($haut - $bas);
                $demeler = fn (int $v) => (int) max(0, min(255, round(($v - (1 - $op) * $papier) / $op)));
                $alpha = max($a, (int) round((1 - $op) * 127));
                imagesetpixel($img, $x, $y, ($alpha << 24) | ($demeler($r) << 16) | ($demeler($g) << 8) | $demeler($b));
            }
        }
    }

    /** Teinte du papier : médiane des pixels du pourtour de l'image. */
    private static function clarteDuPapier(\GdImage $img, int $l, int $h): int
    {
        $valeurs = [];
        $pas = max(1, (int) floor(($l + $h) / 200));
        $lire = function (int $x, int $y) use ($img, &$valeurs) {
            $c = imagecolorat($img, $x, $y);
            if ((($c >> 24) & 0x7F) < 64) { // on ignore les bords déjà transparents
                $valeurs[] = min(($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF);
            }
        };
        for ($x = 0; $x < $l; $x += $pas) {
            $lire($x, 0);
            $lire($x, $h - 1);
        }
        for ($y = 0; $y < $h; $y += $pas) {
            $lire(0, $y);
            $lire($l - 1, $y);
        }
        if (! $valeurs) {
            return 255;
        }
        sort($valeurs);

        return $valeurs[intdiv(count($valeurs), 2)];
    }

    /** Recadre au plus près de l'encre, en ignorant les poussières isolées. */
    private static function recadrer(\GdImage $img): \GdImage
    {
        $l = imagesx($img);
        $h = imagesy($img);
        $lignes = array_fill(0, $h, 0);
        $colonnes = array_fill(0, $l, 0);

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $l; $x++) {
                if (((imagecolorat($img, $x, $y) >> 24) & 0x7F) < 64) {
                    $lignes[$y]++;
                    $colonnes[$x]++;
                }
            }
        }

        $bornes = function (array $comptes, int $seuil): ?array {
            $premier = null;
            $dernier = null;
            foreach ($comptes as $i => $n) {
                if ($n >= $seuil) {
                    $premier ??= $i;
                    $dernier = $i;
                }
            }

            return $premier === null ? null : [$premier, $dernier];
        };
        $enY = $bornes($lignes, max(2, (int) ceil($l * 0.004)));
        $enX = $bornes($colonnes, max(2, (int) ceil($h * 0.004)));
        if (! $enY || ! $enX) {
            throw new InvalidArgumentException("Aucun cachet n'apparaît sur l'image. Prenez la photo de plus près, sur une feuille blanche.");
        }

        $x0 = max(0, $enX[0] - self::MARGE);
        $y0 = max(0, $enY[0] - self::MARGE);
        $x1 = min($l - 1, $enX[1] + self::MARGE);
        $y1 = min($h - 1, $enY[1] + self::MARGE);
        $nl = $x1 - $x0 + 1;
        $nh = $y1 - $y0 + 1;
        if ($nl === $l && $nh === $h) {
            return $img;
        }

        $recadree = self::toileTransparente($nl, $nh);
        imagecopy($recadree, $img, 0, 0, $x0, $y0, $nl, $nh);

        return $recadree;
    }

    private static function toileTransparente(int $l, int $h): \GdImage
    {
        $toile = imagecreatetruecolor($l, $h);
        imagealphablending($toile, false);
        imagesavealpha($toile, true);
        imagefill($toile, 0, 0, imagecolorallocatealpha($toile, 0, 0, 0, 127));

        return $toile;
    }
}
