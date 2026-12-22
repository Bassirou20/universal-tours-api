<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Photos d'un jour du programme (2026-12-22) : « Jour 1, Gorée » avec quelques images de Gorée.
 * Chaque jour garde jusqu'à MAX noms de fichier ; les images restent hors du dossier public,
 * rangées par agence. Deux tailles : la grande pour la page du client, la vignette pour les PDF
 * (qui restent légers) et l'éditeur.
 */
class PhotosProgramme
{
    public const MAX = 4;

    /** Nom d'une photo : 32 caractères tirés au hasard, jamais choisi par l'utilisateur. */
    public const MOTIF = '/^[A-Za-z0-9]{32}\.jpg$/';

    public static function regle(): string
    {
        return 'regex:' . self::MOTIF;
    }

    /** Enregistre l'image reçue (grande et vignette) ; renvoie son nom, ou null si elle ne se lit pas. */
    public static function enregistrer(int $agencyId, UploadedFile $fichier): ?string
    {
        $donnees = @file_get_contents($fichier->getRealPath());
        $img = $donnees !== false ? @imagecreatefromstring($donnees) : false;
        if (! $img) {
            return null;
        }
        $nom = Str::random(32) . '.jpg';
        $disque = Storage::disk('local');
        $disque->put(self::chemin($agencyId, $nom), self::jpeg($img, 1400, 80));
        $disque->put(self::chemin($agencyId, $nom, true), self::jpeg($img, 480, 76));
        imagedestroy($img);

        return $nom;
    }

    /** Chemin absolu de la photo de l'agence, ou null si elle n'existe pas. */
    public static function fichier(int $agencyId, string $nom, bool $vignette = false): ?string
    {
        if (! preg_match(self::MOTIF, $nom)) {
            return null;
        }
        $disque = Storage::disk('local');
        $chemin = self::chemin($agencyId, $nom, $vignette);

        return $disque->exists($chemin) ? $disque->path($chemin) : null;
    }

    /** Vignette en data URI, pour les PDF. */
    public static function pourPdf(int $agencyId, string $nom): ?string
    {
        $f = self::fichier($agencyId, $nom, true) ?? self::fichier($agencyId, $nom);

        return $f ? 'data:image/jpeg;base64,' . base64_encode((string) file_get_contents($f)) : null;
    }

    /**
     * Les photos d'un jour telles qu'enregistrées : seulement des noms valides de cette agence,
     * sans doublon, MAX au plus.
     *
     * @return list<string>
     */
    public static function propres(int $agencyId, mixed $photos): array
    {
        return collect(is_array($photos) ? $photos : [])
            ->filter(fn ($n) => is_string($n) && self::fichier($agencyId, $n) !== null)
            ->unique()->take(self::MAX)->values()->all();
    }

    /** Toutes les photos citées par un programme. */
    public static function duProgramme(mixed $programme): array
    {
        return collect(is_array($programme) ? $programme : [])
            ->flatMap(fn ($j) => is_array($j['photos'] ?? null) ? $j['photos'] : [])
            ->filter(fn ($n) => is_string($n) && preg_match(self::MOTIF, $n))->unique()->values()->all();
    }

    private static function chemin(int $agencyId, string $nom, bool $vignette = false): string
    {
        return sprintf('programme-photos/agency-%d/%s', $agencyId, $vignette ? 'v-' . $nom : $nom);
    }

    private static function jpeg(\GdImage $img, int $largeur, int $qualite): string
    {
        $copie = imagesx($img) > $largeur ? (imagescale($img, $largeur) ?: $img) : $img;
        ob_start();
        imagejpeg($copie, null, $qualite);
        if ($copie !== $img) {
            imagedestroy($copie);
        }

        return (string) ob_get_clean();
    }
}
