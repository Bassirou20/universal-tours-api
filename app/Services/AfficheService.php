<?php

namespace App\Services;

use App\Models\Voyage;
use App\Models\VoyageAffiche;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Enregistre une affiche : l'image est toujours redessinée (JPEG), jamais gardée telle
 * quelle. Elle perd ainsi ses informations cachées (lieu, appareil), tout contenu ajouté
 * au fichier, et pèse moins lourd sans que son texte devienne illisible.
 */
class AfficheService
{
    private const COTE_MAX = 2000;
    private const APERCU_MAX = 480;
    private const PIXELS_MAX = 40_000_000;

    public static function ajouter(Voyage $voyage, UploadedFile $fichier, ?int $departId, ?int $userId): VoyageAffiche
    {
        $source = self::lire($fichier);
        try {
            $image = self::reduire($source, self::COTE_MAX);
            $apercu = self::reduire($source, self::APERCU_MAX);
            $dossier = "voyages/{$voyage->agency_id}/{$voyage->id}";
            $id = (string) Str::uuid();
            $contenu = self::jpeg($image, 88);
            $disque = Storage::disk(VoyageAffiche::DISK);
            $ecrit = $disque->put("{$dossier}/{$id}.jpg", $contenu) && $disque->put("{$dossier}/{$id}-apercu.jpg", self::jpeg($apercu, 80));
            if (! $ecrit) {
                $disque->delete(["{$dossier}/{$id}.jpg", "{$dossier}/{$id}-apercu.jpg"]);
                self::refus("L'affiche n'a pas pu être enregistrée sur le serveur (espace disque ?).");
            }

            return VoyageAffiche::create([
                'agency_id' => $voyage->agency_id, 'voyage_id' => $voyage->id, 'depart_id' => $departId,
                'path' => "{$dossier}/{$id}.jpg", 'apercu_path' => "{$dossier}/{$id}-apercu.jpg",
                'nom' => Str::limit(pathinfo($fichier->getClientOriginalName(), PATHINFO_FILENAME) ?: 'Affiche', 140, ''),
                'taille' => strlen($contenu), 'largeur' => imagesx($image), 'hauteur' => imagesy($image), 'created_by' => $userId,
            ]);
        } finally {
            unset($source, $image, $apercu);
        }
    }

    private static function lire(UploadedFile $fichier): \GdImage
    {
        $chemin = $fichier->getRealPath();
        $info = @getimagesize($chemin);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            self::refus("Ce fichier n'est pas une image JPG, PNG ou WebP.");
        }
        if ($info[0] * $info[1] > self::PIXELS_MAX || max($info[0], $info[1]) > 15000) {
            self::refus("Cette image a trop de pixels. Exportez-la plus petite (2000 pixels suffisent).");
        }
        if ($info[0] < 200 || $info[1] < 200) {
            self::refus('Cette image est trop petite pour une affiche (200 pixels au minimum).');
        }
        @ini_set('memory_limit', '512M');
        $img = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($chemin),
            IMAGETYPE_PNG  => @imagecreatefrompng($chemin),
            default        => @imagecreatefromwebp($chemin),
        };
        if (! $img) {
            self::refus("Cette image est abîmée ou illisible.");
        }
        // Photo prise avec un téléphone : remise dans le bon sens
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $angle = [3 => 180, 6 => -90, 8 => 90][(int) ((@exif_read_data($chemin) ?: [])['Orientation'] ?? 1)] ?? 0;
            if ($angle && ($tournee = imagerotate($img, $angle, 0))) {
                $img = $tournee;
            }
        }

        return $img;
    }

    private static function reduire(\GdImage $src, int $max): \GdImage
    {
        $l = imagesx($src);
        $h = imagesy($src);
        $r = min(1, $max / max($l, $h));
        $nl = max(1, (int) round($l * $r));
        $nh = max(1, (int) round($h * $r));
        $out = imagecreatetruecolor($nl, $nh);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // fond blanc sous une image transparente
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nl, $nh, $l, $h);

        return $out;
    }

    private static function jpeg(\GdImage $img, int $qualite): string
    {
        ob_start();
        imagejpeg($img, null, $qualite);

        return (string) ob_get_clean();
    }

    private static function refus(string $message): never
    {
        throw new HttpResponseException(response()->json(['message' => $message], 422));
    }
}
