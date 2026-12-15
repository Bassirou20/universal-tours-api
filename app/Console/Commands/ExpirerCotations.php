<?php

namespace App\Console\Commands;

use App\Models\Cotation;
use Illuminate\Console\Command;

/**
 * Chaque nuit, une cotation envoyée dont la date de validité est passée devient
 * « Expirée ». Le client ne l'a pas acceptée à temps : le prix est à revoir.
 */
class ExpirerCotations extends Command
{
    protected $signature = 'cotations:expirer';

    protected $description = 'Passe « Expirée » les cotations envoyées dont la validité est passée';

    public function handle(): int
    {
        $n = Cotation::query()->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('statut', 'envoyee')
            ->whereNull('inscription_id')->whereNull('reservation_id')
            ->whereNotNull('valide_jusqu_au')
            ->whereDate('valide_jusqu_au', '<', now()->toDateString())
            ->update(['statut' => 'expiree', 'updated_at' => now()]);

        $this->info("{$n} cotation(s) expirée(s).");

        return self::SUCCESS;
    }
}
