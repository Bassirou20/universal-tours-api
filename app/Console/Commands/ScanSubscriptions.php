<?php

namespace App\Console\Commands;

use App\Mail\AbonnementMail;
use App\Models\Agency;
use App\Models\Notification;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Cycle de vie des abonnements plateforme (flux agence → SaaS).
 *
 * Exécutée quotidiennement, elle :
 *  1. Rappelle aux agences actives dont l'échéance approche (J-{reminder_days})
 *     de renouveler.
 *  2. Rétrograde active → past_due quand l'échéance est dépassée.
 *  3. Rétrograde past_due → suspended après {grace_days} jours de retard.
 *
 * Ne touche JAMAIS aux agences en essai (trial) : leur expiration est gérée
 * par EnsureSubscriptionActive (lecture seule). Ici on ne gère que le payant.
 */
class ScanSubscriptions extends Command
{
    protected $signature = 'subscriptions:scan {--dry-run : Affiche les actions sans les appliquer}';
    protected $description = 'Rappels d\'échéance et rétrogradation des abonnements impayés (active → past_due → suspended)';

    public function handle(): int
    {
        $dry        = (bool) $this->option('dry-run');
        $reminder   = (int) config('billing.reminder_days', 3);
        $grace      = (int) config('billing.grace_days', 7);
        $now        = now();

        $reminders = $downgraded = $suspended = 0;

        // ── 1. Rappels J-{reminder} (agences actives, échéance proche) ──────────
        $soon = Agency::where('status', Agency::STATUS_ACTIVE)
            ->whereNotNull('next_billing_at')
            ->whereBetween('next_billing_at', [$now, $now->copy()->addDays($reminder)])
            ->get();

        foreach ($soon as $agency) {
            if ($this->alreadyNotified($agency->id, 'subscription_reminder', 20)) continue;
            $this->line("Rappel échéance pour {$agency->slug} (le " . $agency->next_billing_at->format('d/m/Y') . ')');
            if (! $dry) {
                NotificationService::notifyAdmins(
                    type:  'subscription_reminder',
                    title: 'Votre abonnement se termine le ' . $agency->next_billing_at->format('d/m/Y'),
                    body:  "Renouvelez-le avant cette date. Sinon, votre équipe ne pourra plus rien enregistrer après {$grace} jours de retard.",
                    url:   '/agency/abonnement',
                    data:  ['next_billing_at' => $agency->next_billing_at->toIso8601String()],
                    agencyId: $agency->id,
                );
                AbonnementMail::envoyer($agency, AbonnementMail::ECHEANCE);
            }
            $reminders++;
        }

        // ── 2. active → past_due (échéance dépassée) ────────────────────────────
        $overdue = Agency::where('status', Agency::STATUS_ACTIVE)
            ->whereNotNull('next_billing_at')
            ->where('next_billing_at', '<', $now)
            ->get();

        foreach ($overdue as $agency) {
            $this->warn("Rétrogradation active vers past_due, {$agency->slug}");
            if (! $dry) {
                $agency->update(['status' => Agency::STATUS_PAST_DUE]);
                NotificationService::notifyAdmins(
                    type:  'subscription_past_due',
                    title: 'Votre abonnement est terminé depuis le ' . $agency->next_billing_at->format('d/m/Y'),
                    body:  'Vous pouvez encore travailler jusqu\'au ' . $agency->next_billing_at->copy()->addDays($grace)->format('d/m/Y') . '. Après cette date, le compte sera suspendu si l\'abonnement n\'est pas payé.',
                    url:   '/agency/abonnement',
                    agencyId: $agency->id,
                );
                AbonnementMail::envoyer($agency, AbonnementMail::RETARD);
            }
            $downgraded++;
        }

        // ── 3. past_due → suspended (au-delà du délai de grâce) ──────────────────
        $cutoff = $now->copy()->subDays($grace);
        $toSuspend = Agency::where('status', Agency::STATUS_PAST_DUE)
            ->whereNotNull('next_billing_at')
            ->where('next_billing_at', '<', $cutoff)
            ->get();

        foreach ($toSuspend as $agency) {
            $this->error("Suspension, past_due vers suspended, {$agency->slug}");
            if (! $dry) {
                $agency->update(['status' => Agency::STATUS_SUSPENDED]);
                NotificationService::notifyAdmins(
                    type:  'subscription_suspended',
                    title: "Compte suspendu : l'abonnement n'a pas été payé",
                    body:  "Votre équipe n'a plus accès à Hironda, mais vos données sont gardées. Le compte rouvre dès que l'abonnement est payé.",
                    url:   '/agency/abonnement',
                    agencyId: $agency->id,
                );
                AbonnementMail::envoyer($agency, AbonnementMail::SUSPENDU);
            }
            $suspended++;
        }

        // ── 4. Essai gratuit : prévenir avant la fin, puis le jour où il se termine ──
        $essais = Agency::where('status', Agency::STATUS_TRIAL)
            ->whereNotNull('trial_ends_at')
            // les essais finis depuis longtemps ne reçoivent rien (pas de rattrapage)
            ->whereBetween('trial_ends_at', [$now->copy()->subDays(3), $now->copy()->addDays($reminder)])
            ->get();

        foreach ($essais as $agency) {
            $fini = $agency->trial_ends_at->isPast();
            $type = $fini ? 'subscription_trial_ended' : 'subscription_trial_ending';
            if ($this->alreadyNotified($agency->id, $type, 24 * 30)) continue;
            $this->line(($fini ? 'Essai terminé' : 'Fin d\'essai proche') . " pour {$agency->slug}");
            if (! $dry) {
                NotificationService::notifyAdmins(
                    type:  $type,
                    title: $fini ? 'Votre essai gratuit est terminé' : 'Votre essai gratuit se termine bientôt',
                    body:  $fini
                        ? "Vous pouvez encore tout consulter, mais plus rien enregistrer. Choisissez une formule pour reprendre : vos données sont gardées."
                        : 'Il se termine le ' . $agency->trial_ends_at->format('d/m/Y') . '. Après cette date, vous pourrez consulter vos données mais plus rien enregistrer. Choisissez une formule pour continuer.',
                    url:   '/agency/abonnement',
                    agencyId: $agency->id,
                );
                AbonnementMail::envoyer($agency, $fini ? AbonnementMail::ESSAI_TERMINE : AbonnementMail::ESSAI_BIENTOT_FINI);
            }
            $reminders++;
        }

        $this->info("=== {$reminders} rappel(s), {$downgraded} past_due, {$suspended} suspension(s)" . ($dry ? ' [DRY-RUN]' : '') . '. ===');
        return self::SUCCESS;
    }

    /**
     * Évite de re-notifier la même agence pour un type donné dans les N dernières heures.
     */
    private function alreadyNotified(int $agencyId, string $type, int $hours): bool
    {
        return Notification::withoutGlobalScopes()
            ->where('agency_id', $agencyId)
            ->where('type', $type)
            ->where('created_at', '>=', now()->subHours($hours))
            ->exists();
    }
}
