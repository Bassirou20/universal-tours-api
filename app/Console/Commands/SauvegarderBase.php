<?php

namespace App\Console\Commands;

use App\Services\Sauvegarde;
use Illuminate\Console\Command;

/**
 * Copie chiffrée de la base et des pièces des clients, gardée 14 jours sur le serveur et, si un
 * disque de sauvegarde est configuré (SAUVEGARDE_DISQUE), envoyée aussi ailleurs.
 */
class SauvegarderBase extends Command
{
    protected $signature = 'sauvegarde:base {--jours= : Nombre de jours gardés sur le serveur}';
    protected $description = 'Sauvegarde la base et les pièces des clients, et les envoie hors du serveur';

    public function handle(): int
    {
        $reussi = $this->etape(function () {
            $f = Sauvegarde::base();
            $this->info('Base sauvegardée : ' . basename($f) . ' (' . $this->taille($f) . ')');
        });
        // Chaque étape a sa chance : une base impossible à copier n'empêche pas de garder les pièces
        $reussi = $this->etape(function () {
            $f = Sauvegarde::pieces();
            $this->info($f ? 'Pièces sauvegardées : ' . basename($f) . ' (' . $this->taille($f) . ')' : 'Pièces : rien de nouveau depuis la dernière copie.');
        }) && $reussi;
        if (Sauvegarde::disque()) {
            $reussi = $this->etape(function () {
                $n = count(Sauvegarde::envoyer());
                $this->info($n ? "Copies envoyées hors du serveur : {$n}" : 'Copies hors du serveur : déjà à jour.');
            }) && $reussi;
        }
        if ($reussi) {
            Sauvegarde::ranger((int) ($this->option('jours') ?: config('database.sauvegarde.jours', 14)));
        }

        return $reussi ? self::SUCCESS : self::FAILURE;
    }

    private function etape(callable $faire): bool
    {
        try {
            $faire();

            return true;
        } catch (\Throwable $e) {
            report($e); // journal, et e-mail à PLATFORM_ALERT_EMAIL
            $this->error($e->getMessage());

            return false;
        }
    }

    private function taille(string $fichier): string
    {
        return number_format(filesize($fichier) / 1024, 0, ',', ' ') . ' Ko';
    }
}
