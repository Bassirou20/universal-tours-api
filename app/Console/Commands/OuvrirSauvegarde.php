<?php

namespace App\Console\Commands;

use App\Support\Coffre;
use Illuminate\Console\Command;

class OuvrirSauvegarde extends Command
{
    protected $signature = 'sauvegarde:ouvrir {fichier : Sauvegarde .sql.gz.chiffre} {--vers= : Fichier .sql.gz à créer}';
    protected $description = 'Déchiffre une sauvegarde de la base pour pouvoir la restaurer';

    public function handle(): int
    {
        $fichier = (string) $this->argument('fichier');
        $fichier = is_file($fichier) ? $fichier : storage_path('app/sauvegardes/' . basename($fichier));
        if (! is_file($fichier)) {
            $this->error("Sauvegarde introuvable : {$fichier}");

            return self::FAILURE;
        }
        $vers = (string) ($this->option('vers') ?: preg_replace('/\.chiffre$/', '', $fichier));
        if (file_exists($vers)) {
            $this->error("Ce fichier existe déjà : {$vers}");

            return self::FAILURE;
        }
        $entree = fopen($fichier, 'rb');
        $sortie = fopen($vers, 'xb');
        @chmod($vers, 0600);
        try {
            Coffre::dechiffrerFlux($entree, $sortie);
        } catch (\RuntimeException $e) {
            fclose($sortie);
            unlink($vers);
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            fclose($entree);
        }
        fclose($sortie);
        $this->info("Sauvegarde lisible : {$vers}. Effacez-la après la restauration.");

        return self::SUCCESS;
    }
}
