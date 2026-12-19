<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Models\Facture;
use App\Models\Notification;
use App\Services\NotificationService;
use App\Support\FactureFilters;
use App\Support\Tenant;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Relance quotidienne : UNE notification par agence qui résume les factures
 * non soldées depuis plus de N jours (nombre, reste dû, plus ancienne).
 *
 *  - « non soldée » se calcule sur les paiements reçus (le statut d'une facture
 *    n'est pas fiable selon le parcours d'encaissement) ;
 *  - la notification du jour remplace celle de la veille si elle n'a pas été lue,
 *    pour ne pas remplir la cloche (avant : une notification par facture et par jour).
 *
 * Multi-tenancy : boucle sur les agences actives, Tenant::set() avant chaque requête.
 */
class ScanOverdueInvoices extends Command
{
    protected $signature = 'notifications:scan-overdue {--days=7 : Ancienneté (jours) à partir de laquelle une facture non soldée est à relancer} {--agency= : Limiter à une agence (id ou slug)}';
    protected $description = 'Notifie chaque agence de ses factures non soldées à relancer (une notification groupée)';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days)->toDateString();

        $agencies = Agency::query()->enService()
            ->when($this->option('agency'), fn ($q, $a) => $q->where(fn ($w) => $w->where('id', (int) $a)->orWhere('slug', $a)))
            ->get();

        $total = 0;
        foreach ($agencies as $agency) {
            Tenant::set($agency->id, false);
            try {
                $total += $this->processAgency($agency, $cutoff, $days);
            } finally {
                Tenant::reset();
            }
        }

        $this->info("=== {$total} agence(s) notifiée(s) sur {$agencies->count()} (factures de plus de {$days} j). ===");
        return self::SUCCESS;
    }

    private function processAgency(Agency $agency, string $cutoff, int $days): int
    {
        $stats = FactureFilters::dues(Facture::query())
            ->whereRaw('date(coalesce(date_facture, created_at)) <= ?', [$cutoff])
            ->selectRaw('count(*) as n, coalesce(sum(' . FactureFilters::SQL_RESTE . '), 0) as reste, min(coalesce(date_facture, created_at)) as plus_ancienne')
            ->first();
        $n = (int) ($stats->n ?? 0);

        // La relance du jour remplace la précédente si elle n'a pas été lue ;
        // les anciennes relances « une par facture » sont classées comme lues.
        Notification::query()->where('type', 'invoice_overdue')->whereNull('read_at')
            ->whereNull('important_at')->where('data->groupe', true)->delete();
        Notification::query()->where('type', 'invoice_overdue')->whereNull('read_at')
            ->update(['read_at' => now()]);

        if ($n === 0) {
            $this->info("[{$agency->slug}] Aucune facture à relancer.");
            return 0;
        }

        $reste = number_format((float) $stats->reste, 0, ',', ' ') . ' ' . ($agency->currency ?: 'XOF');
        $jours = $stats->plus_ancienne
            ? (int) Carbon::parse($stats->plus_ancienne)->startOfDay()->diffInDays(now()->startOfDay())
            : null;

        NotificationService::notifyAll(
            type:  'invoice_overdue',
            title: $n === 1 ? "1 facture à relancer, {$reste}" : "{$n} factures à relancer, {$reste}",
            body:  NotificationService::phrases(
                $n === 1
                    ? "Ce client n'a pas fini de payer" . ($jours ? ', ' . NotificationService::pluriel($jours, 'jour') . ' après la facture' : '')
                    : "Ces clients n'ont pas fini de payer, plus de " . NotificationService::pluriel($days, 'jour') . ' après la facture' . ($jours ? '. La plus ancienne a ' . NotificationService::pluriel($jours, 'jour') : ''),
                'Ouvrez la liste pour les relancer par WhatsApp',
            ),
            url:   '/factures?follow=1',
            data:  ['groupe' => true, 'nombre' => $n, 'reste' => round((float) $stats->reste, 2), 'jours' => $days],
            agencyId: $agency->id,
        );

        $this->info("[{$agency->slug}] {$n} facture(s) à relancer, {$reste}.");
        return 1;
    }
}
