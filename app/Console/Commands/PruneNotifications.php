<?php

namespace App\Console\Commands;

use App\Models\Notification;
use Illuminate\Console\Command;

/**
 * Ménage des notifications : supprime les lues de plus de 60 jours (sauf
 * importantes ou archivées) et toutes celles de plus de 180 jours (sauf
 * importantes), pour garder la cloche et la base légères.
 * Hors contexte agence : sans Tenant, le scope multi-agences ne filtre rien
 * et la purge concerne toutes les agences.
 */
class PruneNotifications extends Command
{
    protected $signature = 'notifications:prune {--read-days=60} {--max-days=180}';
    protected $description = 'Supprime les anciennes notifications (lues et très anciennes)';

    public function handle(): int
    {
        $lues = Notification::query()->withoutGlobalScopes()
            ->whereNotNull('read_at')->whereNull('important_at')->whereNull('archived_at')
            ->where('created_at', '<', now()->subDays((int) $this->option('read-days')))
            ->delete();
        $anciennes = Notification::query()->withoutGlobalScopes()
            ->whereNull('important_at')
            ->where('created_at', '<', now()->subDays((int) $this->option('max-days')))
            ->delete();

        $this->info("{$lues} notification(s) lue(s) et {$anciennes} très ancienne(s) supprimée(s).");
        return self::SUCCESS;
    }
}
