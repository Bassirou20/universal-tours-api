<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Support\Str;

/**
 * Pièces des clients (passeports, photos, justificatifs) : chiffrées sur le disque,
 * déchiffrées seulement au moment où une personne autorisée les ouvre.
 */
class FichiersPrives
{
    /** Enregistre le fichier chiffré sous un nom impossible à deviner, et rend son chemin. */
    public static function enregistrer(UploadedFile $fichier, string $dossier, string $disque): string
    {
        $chemin = $dossier . '/' . $fichier->hashName();
        $source = fopen($fichier->getRealPath(), 'rb');
        try {
            self::ecrire($disque, $chemin, $source);
        } finally {
            fclose($source);
        }

        return $chemin;
    }

    /** Remplace un ancien fichier en clair par sa version chiffrée ; false s'il l'était déjà. */
    public static function chiffrer(string $disque, string $chemin): bool
    {
        $source = Storage::disk($disque)->readStream($chemin);
        if (! $source) {
            return false;
        }
        $copie = fopen('php://temp/maxmemory:4194304', 'w+b');
        stream_copy_to_stream($source, $copie);
        fclose($source);
        rewind($copie);
        if (fread($copie, strlen(Coffre::MARQUE)) === Coffre::MARQUE) {
            fclose($copie);

            return false;
        }
        rewind($copie);
        // D'abord à côté, puis à la place de l'ancien : une coupure ne perd jamais la pièce
        $provisoire = $chemin . '.' . Str::random(6);
        self::ecrire($disque, $provisoire, $copie);
        fclose($copie);
        Storage::disk($disque)->move($provisoire, $chemin);

        return true;
    }

    /** Le contenu en clair, prêt à être envoyé. */
    public static function ouvrir(string $disque, string $chemin): mixed
    {
        $source = Storage::disk($disque)->readStream($chemin);
        abort_unless($source, 404, 'Fichier introuvable.');
        $clair = fopen('php://temp/maxmemory:4194304', 'w+b');
        try {
            Coffre::dechiffrerFlux($source, $clair);
        } finally {
            fclose($source);
        }
        rewind($clair);

        return $clair;
    }

    /** Réponse de téléchargement (ou d'affichage, avec $enLigne) d'une pièce. */
    public static function reponse(string $disque, string $chemin, ?string $nom = null, bool $enLigne = false, array $entetes = []): StreamedResponse
    {
        abort_unless(Storage::disk($disque)->exists($chemin), 404, 'Fichier introuvable.');
        $clair = self::ouvrir($disque, $chemin);
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer((string) fread($clair, 4096)) ?: 'application/octet-stream';
        rewind($clair);
        $nom = str_replace(['/', '\\', '%'], '-', $nom ?: basename($chemin));

        return new StreamedResponse(function () use ($clair) {
            fpassthru($clair);
            fclose($clair);
        }, 200, $entetes + [
            'Content-Type' => $type,
            'Content-Length' => (string) fstat($clair)['size'],
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $enLigne ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT, $nom, Str::ascii($nom) ?: 'document'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @param resource $source */
    private static function ecrire(string $disque, string $chemin, $source): void
    {
        $ferme = fopen('php://temp/maxmemory:4194304', 'w+b');
        Coffre::chiffrerFlux($source, $ferme);
        rewind($ferme);
        $ok = Storage::disk($disque)->writeStream($chemin, $ferme);
        is_resource($ferme) && fclose($ferme);
        if (! $ok) {
            throw new \RuntimeException("Le fichier n'a pas pu être enregistré.");
        }
    }
}
