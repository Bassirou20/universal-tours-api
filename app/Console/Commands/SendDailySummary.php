<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Services\NotificationService;
use App\Support\Tenant;
use Illuminate\Console\Command;

/**
 * Récap quotidien : nombre de réservations + CA encaissé sur la journée
 * pour CHAQUE agence active.
 *
 * À planifier en fin de journée (ex: 19h).
 */
class SendDailySummary extends Command
{
    protected $signature = 'notifications:daily-summary {--agency= : Limiter à une agence (id ou slug)}';
    protected $description = 'Envoie le récapitulatif quotidien à l\'équipe de chaque agence en service';

    public function handle(): int
    {
        $today = now()->toDateString();

        // Restreindre à une agence si l'option --agency est passée
        $agencyOpt = $this->option('agency');
        $agenciesQuery = Agency::query()->enService();
        if ($agencyOpt) {
            $agenciesQuery->where(function ($q) use ($agencyOpt) {
                $q->where('id', (int) $agencyOpt)->orWhere('slug', $agencyOpt);
            });
        }
        $agencies = $agenciesQuery->get();

        $notified = 0;

        foreach ($agencies as $agency) {
            // ── Bascule le contexte tenant ──────────────────────────────────
            Tenant::set($agency->id, false);

            // Le Global Scope ajoute WHERE agency_id = X → données isolées
            $countReservations = Reservation::whereDate('created_at', $today)->count();
            $sumPaiements      = (float) Paiement::whereDate('date_paiement', $today)
                ->where('statut', 'recu')
                ->sum('montant');

            $countVisas = \App\Models\DemandeVisa::whereDate('created_at', $today)->count();

            $countInscriptions = \App\Models\Inscription::whereDate('created_at', $today)->count();

            if ($countReservations === 0 && $countVisas === 0 && $countInscriptions === 0 && $sumPaiements <= 0) {
                $this->info("[{$agency->slug}] Pas d'activité aujourd'hui.");
                continue;
            }

            $sumFmt = number_format($sumPaiements, 0, ',', ' ') . ' ' . ($agency->currency ?: 'XOF');
            $body   = implode(', ', array_filter([
                "{$countReservations} réservation" . ($countReservations > 1 ? 's' : ''),
                $countVisas ? "{$countVisas} demande" . ($countVisas > 1 ? 's' : '') . ' de visa' : null,
                $countInscriptions ? "{$countInscriptions} inscription" . ($countInscriptions > 1 ? 's' : '') . ' à un voyage' : null,
                "{$sumFmt} encaissé" . ($sumPaiements > 0 ? 's' : ''),
            ]));

            // notifyAll utilise le tenant courant → users de cette agence uniquement
            NotificationService::notifyAll(
                type:  'daily_summary',
                title: 'Votre journée du ' . \Illuminate\Support\Carbon::parse($today)->format('d/m/Y'),
                body:  $body,
                url:   "/dashboard",
                data:  [
                    'date'         => $today,
                    'reservations' => $countReservations,
                    'visas'        => $countVisas,
                    'inscriptions' => $countInscriptions,
                    'paiements'    => $sumPaiements,
                ],
            );

            $notified++;
            $this->info("[{$agency->slug}] Récap envoyé : {$body}");
        }

        // Cleanup contexte tenant
        Tenant::reset();

        $this->info("=== {$notified} agence(s) notifiée(s) sur {$agencies->count()} ===");
        return self::SUCCESS;
    }
}
