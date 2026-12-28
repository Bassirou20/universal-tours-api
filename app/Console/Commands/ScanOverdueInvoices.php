<?php

namespace App\Console\Commands;

use App\Mail\RappelsMail;
use App\Models\Agency;
use App\Models\Facture;
use App\Models\Notification;
use App\Services\NotificationService;
use App\Support\FactureFilters;
use App\Support\SuiviPar;
use App\Support\Tenant;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Relance quotidienne : UNE notification par agence qui résume les factures
 * non soldées depuis plus de N jours (nombre, reste dû, plus ancienne).
 *
 *  - « non soldée » se calcule sur les paiements reçus (le statut d'une facture
 *    n'est pas fiable selon le parcours d'encaissement) ;
 *  - la notification du jour remplace celle de la veille si elle n'a pas été lue,
 *    pour ne pas remplir la cloche (avant : une notification par facture et par jour) ;
 *  - par e-mail aussi, mais seulement le jour où une nouvelle facture entre dans la liste :
 *    toutes aux responsables et au comptable, à chaque autre membre celles de ses ventes.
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

        // Celles déjà annoncées, lues avant que la relance d'hier soit retirée
        $avant = (array) (Notification::query()->where('type', 'invoice_overdue')->where('data->groupe', true)->latest('id')->first()?->data['cles'] ?? []);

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

        $cles = $this->aRelancer($cutoff)->orderBy('factures.id')->pluck('factures.id')->map(fn ($id) => (int) $id)->all();
        $reste = self::argent((float) $stats->reste, $agency);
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
            data:  ['groupe' => true, 'nombre' => $n, 'reste' => round((float) $stats->reste, 2), 'jours' => $days, 'cles' => $cles],
            agencyId: $agency->id,
        );

        $this->info("[{$agency->slug}] {$n} facture(s) à relancer, {$reste}.");

        $nouvelles = array_values(array_diff($cles, $avant));
        if ($nouvelles !== []) {
            $this->ecrire($agency, $cutoff, $days, $nouvelles);
        }

        return 1;
    }

    private function aRelancer(string $cutoff): Builder
    {
        return FactureFilters::dues(Facture::query())->whereRaw('date(coalesce(factures.date_facture, factures.created_at)) <= ?', [$cutoff]);
    }

    /** Un e-mail par personne concernée, seulement si une nouvelle facture la concerne. */
    private function ecrire(Agency $agency, string $cutoff, int $days, array $nouvelles): void
    {
        $client = fn ($q) => $q->withTrashed()->select('id', 'nom', 'prenom');
        $items = $this->aRelancer($cutoff)
            ->select('factures.*')->selectRaw(FactureFilters::SQL_RESTE . ' as reste_calc')
            ->with(['reservation.client' => $client, 'demandeVisa.client' => $client, 'inscription.client' => $client, 'dossier.client' => $client])
            ->orderByRaw('coalesce(factures.date_facture, factures.created_at)')->orderBy('factures.id')->get()
            ->map(fn (Facture $f) => [
                'suivi_par' => SuiviPar::id($f),
                'nouvelle' => in_array($f->id, $nouvelles, true),
                'reste' => (float) $f->reste_calc,
                'nom' => ($c = $f->clientPayeur()) ? NotificationService::nom($c) : "Facture {$f->numero}",
                'quoi' => ($c ? "facture {$f->numero} " : '') . 'du ' . Carbon::parse($f->date_facture ?? $f->created_at)->format('d/m/Y')
                    . ', reste ' . self::argent((float) $f->reste_calc, $agency),
            ])->all();

        foreach (SuiviPar::repartir($agency->id, $items, comptable: true) as [$membre, $siennes]) {
            $neuves = array_values(array_filter($siennes, fn (array $i) => $i['nouvelle']));
            if ($neuves === []) {
                continue;
            }
            $anciennes = array_values(array_filter($siennes, fn (array $i) => ! $i['nouvelle']));
            $n = count($siennes);
            $titre = ($n === 1 ? '1 facture à relancer, ' : "{$n} factures à relancer, ") . self::argent(array_sum(array_column($siennes, 'reste')), $agency);
            $s = fn (array $liste) => count($liste) > 1 ? 's' : '';
            RappelsMail::envoyerListe($membre, $titre, array_values(array_filter([
                RappelsMail::bloc(count($neuves) . ($anciennes ? " nouvelle{$s($neuves)}" : '') . " facture{$s($neuves)} à relancer", $neuves),
                $anciennes ? RappelsMail::bloc(count($anciennes) . " facture{$s($anciennes)} toujours en attente", $anciennes) : null,
            ])), $agency->name, [
                'intro' => ($n === 1 ? "Cette facture n'est pas encore soldée" : 'Ces factures ne sont pas encore soldées') . " chez {$agency->name}"
                    . ', plus de ' . NotificationService::pluriel($days, 'jour') . ' après ' . ($n === 1 ? 'sa' : 'leur') . ' date.',
                'chemin' => '/factures?follow=1',
                'bouton' => 'Voir les factures',
                'pied' => "Vous recevez cet e-mail quand une nouvelle facture est à relancer. Vous pouvez écrire au client depuis l'application.",
            ]);
        }
    }

    private static function argent(float $montant, Agency $agency): string
    {
        return number_format($montant, 0, ',', ' ') . ' ' . ($agency->currency ?: 'XOF');
    }
}
