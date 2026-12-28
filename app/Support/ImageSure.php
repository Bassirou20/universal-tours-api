<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Ouvre une image envoyée par un utilisateur. Un petit fichier peut annoncer une image
 * immense (30 000 × 30 000 pixels) qui, une fois décodée, remplirait la mémoire du serveur :
 * la taille est lue dans l'en-tête et refusée avant de décoder.
 */
class ImageSure
{
    public const PIXELS_MAX = 50_000_000;

    public const COTE_MAX = 15_000;

    /** L'image décodée ; null si le fichier n'est pas une image JPG, PNG ou WebP lisible. */
    public static function ouvrir(string $chemin, string $champ = 'photo'): ?\GdImage
    {
        $info = @getimagesize($chemin);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return null;
        }
        if ($info[0] * $info[1] > self::PIXELS_MAX || max($info[0], $info[1]) > self::COTE_MAX) {
            throw ValidationException::withMessages([$champ => 'Cette image a trop de pixels. Enregistrez-la plus petite (2000 pixels de large suffisent), puis renvoyez-la.']);
        }
        $donnees = @file_get_contents($chemin);

        return ($donnees !== false ? @imagecreatefromstring($donnees) : false) ?: null;
    }
}
