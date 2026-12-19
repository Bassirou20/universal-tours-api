<?php

namespace App\Console\Commands;

use App\Services\ChiffrerDonnees;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Copie complète de la base, compressée et chiffrée, gardée 14 jours sur le serveur et, si un
 * disque de sauvegarde est configuré (SAUVEGARDE_DISQUE), envoyée aussi ailleurs.
 */
class SauvegarderBase extends Command
{
    protected $signature = 'sauvegarde:base {--jours= : Nombre de jours gardés sur le serveur}';
    protected $description = 'Sauvegarde la base de données (copie compressée datée)';

    public function handle(): int
    {
        $c = config('database.connections.mysql');
        $dossier = storage_path('app/sauvegardes');
        @mkdir($dossier, 0700, true);
        $nom = $c['database'] . '-' . now()->format('Y-m-d-His') . '.sql.gz';
        $chemin = $dossier . DIRECTORY_SEPARATOR . $nom;

        // Le mot de passe passe par l'environnement : il n'apparaît pas dans la liste des processus
        $p = new Process([(string) config('database.sauvegarde.mysqldump', 'mysqldump'), '--single-transaction', '--routines', '--no-tablespaces',
            '-h', (string) $c['host'], '-P', (string) $c['port'], '-u', (string) $c['username'], (string) $c['database']],
            null, ['MYSQL_PWD' => (string) $c['password']], null, 600);
        $gz = gzopen($chemin, 'wb6');
        $p->run(function ($type, $sortie) use ($gz) {
            if ($type === Process::OUT) {
                gzwrite($gz, $sortie);
            }
        });
        gzclose($gz);
        if (! $p->isSuccessful() || filesize($chemin) < 200) {
            @unlink($chemin);
            $this->error('Sauvegarde impossible : ' . trim($p->getErrorOutput() ?: 'mysqldump introuvable (MYSQLDUMP_PATH)'));
            report(new \RuntimeException('Sauvegarde de la base impossible : ' . trim($p->getErrorOutput())));

            return self::FAILURE;
        }

        // La copie est chiffrée : volée sur le serveur ou ailleurs, elle ne livre rien
        $chemin = ChiffrerDonnees::fermerSauvegarde($chemin);
        $nom = basename($chemin);

        if ($disque = config('database.sauvegarde.disque')) {
            Storage::disk($disque)->put('sauvegardes/' . $nom, fopen($chemin, 'rb'));
        }

        $jours = (int) ($this->option('jours') ?: config('database.sauvegarde.jours', 14));
        foreach (glob($dossier . DIRECTORY_SEPARATOR . '*.sql.gz*') ?: [] as $f) {
            if (filemtime($f) < now()->subDays($jours)->getTimestamp()) {
                unlink($f);
            }
        }
        $this->info("Sauvegarde faite : {$nom} (" . round(filesize($chemin) / 1024) . ' Ko)' . ($disque ? ", copiée sur « {$disque} »" : ''));

        return self::SUCCESS;
    }
}
