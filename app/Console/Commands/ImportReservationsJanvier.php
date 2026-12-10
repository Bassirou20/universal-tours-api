<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Services\ImportVentes;
use App\Support\Tenant;
use Illuminate\Console\Command;

/** Import d'un état des ventes Excel. Relancer le même fichier, ou une version corrigée, ne crée aucun double. */
class ImportReservationsJanvier extends Command
{
    protected $signature = 'reservations:import
        {path : Fichier xlsx, chemin complet ou depuis le projet}
        {--agence= : Id de l\'agence (obligatoire)}
        {--feuille= : Nom de la feuille (la feuille active sinon)}
        {--annee= : Année des dates écrites jour/mois}
        {--ecrire : Écrire en base ; sans cette option, le fichier est seulement vérifié}';

    protected $description = 'Importe un état des ventes Excel sans créer de double';

    public function handle(): int
    {
        $agence = Agency::find((int) $this->option('agence'));
        if (! $agence) {
            $this->error('Indiquez l\'agence : --agence=ID');

            return self::FAILURE;
        }
        $chemin = file_exists($this->argument('path')) ? $this->argument('path') : base_path($this->argument('path'));
        if (! file_exists($chemin)) {
            $this->error('Fichier introuvable : ' . $this->argument('path'));

            return self::FAILURE;
        }
        Tenant::set($agence->id, false);
        try {
            $lignes = ImportVentes::lire($chemin, (int) ($this->option('annee') ?: now()->year), $this->option('feuille'))['lignes'];
            $b = (new ImportVentes())->importer($lignes, $agence->id, basename($chemin), (bool) $this->option('ecrire'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            Tenant::reset();
        }
        $this->line(count($lignes) . " ventes lues : {$b['nouvelles']} nouvelles, {$b['connues']} déjà connues (dont {$b['corrigees']} au montant corrigé), {$b['supprimees']} dans la corbeille.");
        foreach ($b['a_verifier'] as $v) {
            $this->warn("  Ligne {$v['ligne']} ({$v['client']}) : {$v['raison']}");
        }
        $this->info($this->option('ecrire') ? 'Écrit.' : 'Vérification seulement : ajoutez --ecrire pour enregistrer.');

        return self::SUCCESS;
    }
}
