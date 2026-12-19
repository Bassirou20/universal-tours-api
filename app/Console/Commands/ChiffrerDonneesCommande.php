<?php

namespace App\Console\Commands;

use App\Services\ChiffrerDonnees;
use Illuminate\Console\Command;

/** À lancer une fois après la mise à jour de sécurité ; relancer ne change rien. */
class ChiffrerDonneesCommande extends Command
{
    protected $signature = 'donnees:chiffrer';
    protected $description = 'Chiffre les numéros de passeport, les pièces des clients et les sauvegardes encore en clair';

    public function handle(): int
    {
        $this->line('Numéros de passeport chiffrés : ' . ChiffrerDonnees::enBase());
        $this->line('Pièces des clients chiffrées : ' . ChiffrerDonnees::fichiers());
        $this->line('Sauvegardes chiffrées : ' . ChiffrerDonnees::sauvegardes());
        $this->warn("Gardez APP_KEY hors du serveur (coffre de mots de passe) : sans elle, ces données sont perdues.");

        return self::SUCCESS;
    }
}
