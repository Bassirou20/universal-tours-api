<?php

namespace App\Console\Commands;

use App\Services\Sauvegarde;
use App\Support\Coffre;
use Illuminate\Console\Command;

class OuvrirSauvegarde extends Command
{
    protected $signature = 'sauvegarde:ouvrir {fichier? : Copie à ouvrir ; sans rien, affiche la liste} {--vers= : Fichier lisible à créer}';
    protected $description = 'Déchiffre une copie de la base ou des pièces, du serveur ou de l\'hébergeur extérieur, pour la restaurer';

    public function handle(): int
    {
        $fichier = (string) $this->argument('fichier');
        if ($fichier === '') {
            return $this->lister();
        }
        $fichier = is_file($fichier) ? $fichier : Sauvegarde::dossier() . '/' . basename($fichier);
        if (! is_file($fichier) && Sauvegarde::disque()) {
            try {
                Sauvegarde::rapporter(basename($fichier), $fichier);
                $this->line("Copie rapportée de l'hébergeur extérieur.");
            } catch (\Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }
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
        $sortie = @fopen($vers, 'xb');
        if (! $sortie) {
            fclose($entree);
            $this->error("Impossible d'écrire ici : {$vers}");

            return self::FAILURE;
        }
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

    private function lister(): int
    {
        $lignes = [];
        foreach (Sauvegarde::trouver('*.chiffre') as $f) {
            $lignes[basename($f)] = [basename($f), number_format(filesize($f) / 1024, 0, ',', ' ') . ' Ko', 'serveur'];
        }
        if (Sauvegarde::disque()) {
            try {
                foreach (Sauvegarde::distantes() as $nom => $d) {
                    $lignes[$nom] = [$nom, number_format($d['taille'] / 1024, 0, ',', ' ') . ' Ko', isset($lignes[$nom]) ? 'serveur et extérieur' : 'extérieur'];
                }
            } catch (\Throwable $e) {
                $this->warn('Copies extérieures non lues : ' . $e->getMessage());
            }
        }
        ksort($lignes);
        $this->table(['Copie', 'Taille', 'Où'], array_values($lignes));

        return self::SUCCESS;
    }
}
