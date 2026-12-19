<?php

namespace App\Console\Commands;

use App\Exceptions\SauvegardeImpossible;
use App\Services\Sauvegarde;
use Illuminate\Console\Command;

/** Une sauvegarde jamais relue n'est qu'un espoir : celle-ci est rapportée et ouverte chaque semaine. */
class VerifierSauvegarde extends Command
{
    protected $signature = 'sauvegarde:verifier {--verrou : Vérifie aussi que ce serveur ne peut pas effacer les copies extérieures}';
    protected $description = 'Rapporte les dernières copies et vérifie qu\'elles se relisent en entier';

    public function handle(): int
    {
        try {
            $ailleurs = Sauvegarde::disque() !== null;
            $copies = $ailleurs ? Sauvegarde::distantes() : $this->surLeServeur();
            $this->line($ailleurs ? 'Copies hors du serveur : ' . count($copies) : 'Aucun hébergeur extérieur : les copies du serveur sont relues.');
            foreach (['base' => '.sql.gz.chiffre', 'pièces' => '.zip.chiffre'] as $quoi => $fin) {
                $noms = array_values(array_filter(array_keys($copies), fn ($nom) => str_ends_with($nom, $fin)));
                // Le nom porte la date : après un rattrapage, l'ordre d'envoi ne dit pas laquelle est la plus récente
                usort($noms, fn ($a, $b) => self::quand($a) <=> self::quand($b));
                $this->relire($quoi, $noms ? end($noms) : null, $ailleurs);
            }
            if ($this->option('verrou') && $ailleurs) {
                match (Sauvegarde::verrouActif()) {
                    true => $this->info('Verrou actif : ce serveur ne peut pas effacer les copies.'),
                    false => throw new SauvegardeImpossible("Le verrou n'est pas actif : une copie d'essai a pu être effacée. Réglez « Object Lock » et sa durée par défaut sur l'espace."),
                    null => $this->line('Verrou : non pris en charge par ce disque.'),
                };
            }
        } catch (\Throwable $e) {
            report($e);
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function relire(string $quoi, ?string $nom, bool $ailleurs): void
    {
        if (! $nom) {
            if ($quoi === 'base') {
                throw new SauvegardeImpossible("Aucune copie de la base n'a été trouvée.");
            }
            $this->line('Pièces : aucune copie.');

            return;
        }
        // La base est copiée chaque nuit, les pièces au moins chaque semaine
        $date = self::quand($nom);
        if ($date < now()->subDays($quoi === 'base' ? 2 : 9)->format('Y-m-d-His')) {
            throw new SauvegardeImpossible("La dernière copie ({$quoi}) date du " . implode('/', array_reverse(explode('-', substr($date, 0, 10)))) . " : les suivantes n'ont pas été faites.");
        }
        $chemin = Sauvegarde::dossier() . '/' . $nom;
        if ($ailleurs) {
            $chemin = Sauvegarde::dossier() . '/rapport-' . bin2hex(random_bytes(6)) . '.part';
            Sauvegarde::rapporter($nom, $chemin);
        }
        try {
            $this->info(mb_convert_case($quoi, MB_CASE_TITLE) . " : {$nom} se relit en entier (" . Sauvegarde::relire($chemin, $nom) . ').');
        } finally {
            $ailleurs && @unlink($chemin);
        }
    }

    /** « base-2026-12-19-020002.sql.gz.chiffre » : 2026-12-19-020002 */
    private static function quand(string $nom): string
    {
        return preg_match('/\d{4}-\d{2}-\d{2}-\d{6}/', $nom, $m) ? $m[0] : '';
    }

    private function surLeServeur(): array
    {
        return array_flip(array_map('basename', Sauvegarde::trouver('*.chiffre')));
    }
}
