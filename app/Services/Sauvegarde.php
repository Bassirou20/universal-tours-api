<?php

namespace App\Services;

use App\Exceptions\SauvegardeImpossible;
use App\Support\Coffre;
use Aws\Exception\AwsException;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Copies de sécurité : la base, et les pièces rangées à côté d'elle (documents des clients,
 * logos, cachets, photos, affiches). Tout est chiffré avant de quitter le serveur.
 */
class Sauvegarde
{
    /** Dossier des copies chez l'hébergeur extérieur. */
    public const DOSSIER_DISTANT = 'sauvegardes';

    /** Dossiers de storage/app qui ne sont pas des pièces à garder. */
    private const HORS_PIECES = ['sauvegardes', 'imports'];

    /** Sans changement, les pièces sont quand même recopiées chaque semaine : la copie extérieure expire. */
    private const PIECES_JOURS = 7;

    public static function dossier(): string
    {
        $dossier = storage_path('app/sauvegardes');
        is_dir($dossier) || @mkdir($dossier, 0700, true);

        return $dossier;
    }

    // ── Fabriquer ───────────────────────────────────────────────────────────

    /** Copie la base et rend le chemin du fichier chiffré. */
    public static function base(): string
    {
        $c = config('database.connections.mysql');
        $chemin = self::dossier() . '/' . $c['database'] . '-' . now()->format('Y-m-d-His') . '.sql.gz';

        // Le mot de passe passe par l'environnement : il n'apparaît pas dans la liste des processus
        $p = new Process([(string) config('database.sauvegarde.mysqldump', 'mysqldump'), '--single-transaction', '--routines', '--no-tablespaces',
            '-h', (string) $c['host'], '-P', (string) $c['port'], '-u', (string) $c['username'], (string) $c['database']],
            null, ['MYSQL_PWD' => (string) $c['password']], null, 600);
        $gz = gzopen($chemin, 'wb6');
        @chmod($chemin, 0600);
        $fin = '';
        $p->run(function ($type, $sortie) use ($gz, &$fin) {
            if ($type === Process::OUT) {
                gzwrite($gz, $sortie);
                $fin = substr($fin . $sortie, -200);
            }
        });
        gzclose($gz);
        // mysqldump écrit cette ligne en dernier : sans elle, la copie est coupée
        if (! $p->isSuccessful() || ! str_contains($fin, 'Dump completed')) {
            @unlink($chemin);
            throw new SauvegardeImpossible("La base n'a pas pu être copiée : " . (trim($p->getErrorOutput()) ?: 'copie incomplète, ou mysqldump introuvable (MYSQLDUMP_PATH)'));
        }

        return ChiffrerDonnees::fermerSauvegarde($chemin);
    }

    /** Copie les pièces ; null s'il n'y en a pas ou si rien n'a changé depuis la dernière copie. */
    public static function pieces(): ?string
    {
        for ($essai = 1; ; $essai++) {
            $fichiers = self::listePieces();
            if ($fichiers === []) {
                return null;
            }
            // L'empreinte est dans le nom : inutile de retenir quoi que ce soit ailleurs
            $empreinte = substr(hash('sha256', (string) json_encode($fichiers, JSON_INVALID_UTF8_SUBSTITUTE)), 0, 12);
            $derniere = self::derniere('pieces-*.zip.chiffre');
            if ($derniere && str_contains(basename($derniere), $empreinte) && filemtime($derniere) > now()->subDays(self::PIECES_JOURS)->getTimestamp()) {
                return null;
            }
            $chemin = self::dossier() . '/pieces-' . now()->format('Y-m-d-His') . "-{$empreinte}.zip";
            if (self::archiver($chemin, array_keys($fichiers))) {
                return ChiffrerDonnees::fermerSauvegarde($chemin);
            }
            @unlink($chemin);
            if ($essai === 2) { // une pièce effacée pendant la copie suffit à la gêner : on recommence une fois
                throw new SauvegardeImpossible("Les pièces des clients n'ont pas pu être copiées : fichier illisible ou disque plein.");
            }
        }
    }

    /** @return array<string, string> chemin dans storage/app => taille et date */
    private static function listePieces(): array
    {
        $racine = str_replace('\\', '/', storage_path('app'));
        if (! is_dir($racine)) {
            return [];
        }
        $liste = [];
        $tri = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($racine, \FilesystemIterator::SKIP_DOTS),
            fn (\SplFileInfo $f) => ! str_starts_with($f->getFilename(), '.')
                && ! (str_replace('\\', '/', $f->getPath()) === $racine && in_array($f->getFilename(), self::HORS_PIECES, true)),
        );
        foreach (new \RecursiveIteratorIterator($tri) as $f) {
            if ($f->isFile()) {
                $liste[substr(str_replace('\\', '/', $f->getPathname()), strlen($racine) + 1)] = $f->getSize() . '|' . $f->getMTime();
            }
        }
        ksort($liste);

        return $liste;
    }

    /** @param array<int, string> $fichiers */
    private static function archiver(string $chemin, array $fichiers): bool
    {
        $zip = new ZipArchive();
        if ($zip->open($chemin, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            return false;
        }
        foreach ($fichiers as $f) {
            if (! is_readable(storage_path('app/' . $f)) || ! $zip->addFile(storage_path('app/' . $f), $f)) {
                @$zip->close();

                return false;
            }
        }

        return @$zip->close() && is_file($chemin) && @chmod($chemin, 0600);
    }

    // ── Envoyer ─────────────────────────────────────────────────────────────

    public static function disque(): ?string
    {
        return config('database.sauvegarde.disque') ?: null;
    }

    /**
     * Envoie ce qui manque là-bas : une nuit ratée est rattrapée la suivante.
     *
     * @return array<int, string> noms envoyés
     */
    public static function envoyer(): array
    {
        try {
            $labas = self::distantes();
            $envoyes = [];
            foreach (glob(self::dossier() . '/*.chiffre') ?: [] as $f) {
                if (($labas[basename($f)]['taille'] ?? null) !== filesize($f)) {
                    self::deposer(self::DOSSIER_DISTANT . '/' . basename($f), $f);
                    $envoyes[] = basename($f);
                }
            }

            return $envoyes;
        } catch (\Throwable $e) {
            throw new SauvegardeImpossible("La copie n'a pas pu être envoyée hors du serveur : " . self::cause($e), 0, $e);
        }
    }

    /** @return array<string, array{taille: int, date: int}> copies présentes chez l'hébergeur extérieur */
    public static function distantes(): array
    {
        $liste = [];
        try {
            foreach (Storage::disk(self::disque())->getDriver()->listContents(self::DOSSIER_DISTANT, false) as $f) {
                if ($f->isFile()) {
                    $liste[basename($f->path())] = ['taille' => (int) $f->fileSize(), 'date' => (int) $f->lastModified()];
                }
            }
        } catch (\Throwable $e) {
            throw new SauvegardeImpossible(self::cause($e), 0, $e);
        }
        ksort($liste);

        return $liste;
    }

    private static function deposer(string $cle, string $fichier): void
    {
        $disque = Storage::disk(self::disque());
        if ($disque instanceof AwsS3V3Adapter) {
            // L'empreinte MD5 fait refuser par l'hébergeur un fichier abîmé en route ; un espace verrouillé peut l'exiger
            $disque->getClient()->putObject(['Bucket' => $disque->getConfig()['bucket'], 'Key' => $cle, 'SourceFile' => $fichier,
                'ContentMD5' => base64_encode((string) md5_file($fichier, true)), 'ContentType' => 'application/octet-stream']);

            return;
        }
        $flux = fopen($fichier, 'rb');
        $ok = $disque->writeStream($cle, $flux);
        is_resource($flux) && fclose($flux);
        if (! $ok) {
            throw new \RuntimeException('écriture refusée');
        }
    }

    /** Rapporte une copie extérieure dans $vers. */
    public static function rapporter(string $nom, string $vers): void
    {
        $source = $sortie = null;
        try {
            $source = Storage::disk(self::disque())->readStream(self::DOSSIER_DISTANT . '/' . $nom);
            $sortie = fopen($vers, 'wb');
            @chmod($vers, 0600);
            if (! $source || ! $sortie || stream_copy_to_stream($source, $sortie) === false) {
                throw new \RuntimeException('copie introuvable ou illisible');
            }
        } catch (\Throwable $e) {
            is_resource($sortie) && fclose($sortie);
            @unlink($vers);
            throw new SauvegardeImpossible("La copie « {$nom} » n'a pas pu être rapportée : " . self::cause($e), 0, $e);
        } finally {
            is_resource($source) && fclose($source);
            is_resource($sortie) && fclose($sortie);
        }
    }

    /**
     * Essaie d'effacer pour de bon une copie d'essai : true si l'hébergeur refuse (verrou actif),
     * false si elle s'efface, null si ce disque ne connaît pas les verrous.
     */
    public static function verrouActif(): ?bool
    {
        $disque = Storage::disk(self::disque());
        if (! $disque instanceof AwsS3V3Adapter) {
            return null;
        }
        $objet = ['Bucket' => $disque->getConfig()['bucket'], 'Key' => 'verification/verrou.txt'];
        try {
            $texte = 'Essai du verrou, ' . now()->toIso8601String();
            $depot = $disque->getClient()->putObject($objet + ['Body' => $texte, 'ContentMD5' => base64_encode(md5($texte, true)), 'ContentType' => 'text/plain']);
        } catch (\Throwable $e) {
            throw new SauvegardeImpossible("L'essai du verrou a échoué : " . self::cause($e), 0, $e);
        }
        if (blank($depot['VersionId'] ?? null)) {
            return false; // sans versions, l'espace n'a pas de verrou
        }
        try {
            $disque->getClient()->deleteObject($objet + ['VersionId' => $depot['VersionId']]);

            return false;
        } catch (AwsException $e) {
            if ($e->getStatusCode() === 403) {
                return true;
            }
            throw new SauvegardeImpossible("L'essai du verrou a échoué : " . self::cause($e), 0, $e);
        }
    }

    // ── Relire et ranger ────────────────────────────────────────────────────

    /** Ouvre une copie en entier et dit ce qu'elle contient ; lève une exception si elle est abîmée. */
    public static function relire(string $chemin, string $nom): string
    {
        $clair = self::dossier() . '/relecture-' . bin2hex(random_bytes(6)) . '.part';
        $entree = fopen($chemin, 'rb');
        $sortie = fopen($clair, 'xb');
        @chmod($clair, 0600);
        try {
            Coffre::dechiffrerFlux($entree, $sortie);
            fclose($sortie);

            return str_contains($nom, '.zip') ? self::relireArchive($clair) : self::relireBase($clair);
        } catch (\Throwable $e) {
            throw new SauvegardeImpossible("La copie « {$nom} » ne se relit pas : " . $e->getMessage(), 0, $e);
        } finally {
            is_resource($entree) && fclose($entree);
            is_resource($sortie) && fclose($sortie);
            @unlink($clair);
        }
    }

    private static function relireBase(string $clair): string
    {
        $gz = gzopen($clair, 'rb');
        $tables = 0;
        $fin = '';
        while (! gzeof($gz) && ($morceau = gzgets($gz, 1048576)) !== false) {
            $tables += str_starts_with($morceau, 'CREATE TABLE') ? 1 : 0;
            $fin = substr($fin . $morceau, -200);
        }
        gzclose($gz);
        if (! $tables || ! str_contains($fin, 'Dump completed')) {
            throw new \RuntimeException('la copie de la base est coupée');
        }

        return "{$tables} tables";
    }

    private static function relireArchive(string $clair): string
    {
        $zip = new ZipArchive();
        if ($zip->open($clair, ZipArchive::CHECKCONS) !== true) {
            throw new \RuntimeException("l'archive des pièces est abîmée");
        }
        try {
            $n = $zip->numFiles;
            for ($i = 0; $i < $n; $i++) {
                $flux = $zip->getStreamIndex($i);
                $crc = hash_init('crc32b');
                while ($flux && ! feof($flux)) {
                    hash_update($crc, (string) fread($flux, 1048576));
                }
                if (! $flux || hexdec(hash_final($crc)) !== ($zip->statIndex($i)['crc'] ?? null)) {
                    throw new \RuntimeException('pièce abîmée, ' . $zip->getNameIndex($i));
                }
                fclose($flux);
            }
        } finally {
            $zip->close();
        }

        return $n . ($n > 1 ? ' fichiers' : ' fichier');
    }

    /** Efface les copies du serveur trop anciennes, jamais la dernière de chaque sorte. */
    public static function ranger(int $jours): void
    {
        $garder = array_filter([self::derniere('*.sql.gz*'), self::derniere('pieces-*.zip.chiffre')]);
        foreach ([...self::trouver('*.sql.gz*'), ...self::trouver('pieces-*.zip.chiffre')] as $f) {
            if (! in_array($f, $garder, true) && filemtime($f) < now()->subDays($jours)->getTimestamp()) {
                unlink($f);
            }
        }
        // Restes d'une copie interrompue
        foreach ([...self::trouver('*.zip'), ...self::trouver('*.part')] as $f) {
            if (filemtime($f) < now()->subHours(6)->getTimestamp()) {
                unlink($f);
            }
        }
    }

    /** La plus récente des copies du serveur qui répondent à ce modèle. */
    public static function derniere(string $modele): ?string
    {
        $liste = self::trouver($modele);
        usort($liste, fn ($a, $b) => [filemtime($a), $a] <=> [filemtime($b), $b]);

        return $liste ? end($liste) : null;
    }

    /** @return array<int, string> */
    public static function trouver(string $modele): array
    {
        return glob(self::dossier() . '/' . $modele) ?: [];
    }

    /** La vraie cause, en clair, derrière une erreur de l'hébergeur extérieur. */
    private static function cause(\Throwable $e): string
    {
        for ($x = $e; $x; $x = $x->getPrevious()) {
            if ($x instanceof AwsException) {
                return match (true) {
                    $x->isConnectionError() => "l'hébergeur des sauvegardes ne répond pas (SAUVEGARDE_ENDPOINT, ou sa connexion)",
                    in_array($x->getAwsErrorCode(), ['InvalidAccessKeyId', 'SignatureDoesNotMatch'], true) => 'clé refusée (SAUVEGARDE_CLE_ID, SAUVEGARDE_CLE)',
                    $x->getAwsErrorCode() === 'NoSuchBucket' => 'espace introuvable (SAUVEGARDE_BUCKET)',
                    $x->getStatusCode() === 403 => "cette clé n'a pas le droit d'utiliser cet espace",
                    default => trim($x->getAwsErrorCode() . ' ' . $x->getAwsErrorMessage()) ?: 'erreur ' . $x->getStatusCode(),
                };
            }
        }

        return $e->getMessage();
    }
}
