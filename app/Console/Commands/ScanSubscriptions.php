<?php

namespace App\Console\Commands;

use App\Mail\AbonnementMail;
use App\Models\Agency;
use App\Services\NotificationService;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cycle de vie des abonnements plateforme (flux agence → SaaS).
 *
 * Exécutée chaque matin, elle :
 *  1. Prévient le propriétaire 5 jours avant la fin de l'abonnement, la veille et le
 *     jour même, pour qu'il le prolonge (notification et e-mail). Pareil pour l'essai.
 *  2. Rétrograde active → past_due quand l'échéance est dépassée, et le dit le lendemain.
 *  3. Rétrograde past_due → suspended après {grace_days} jours de retard.
 *
 * Chaque rappel ne part qu'une fois par échéance (table rappels_abonnement). Si un matin
 * manque, celui de J-5 part encore jusqu'à J-2, et celui de la fin d'essai jusqu'à 3 jours après.
 */
class ScanSubscriptions extends Command
{
    protected $signature = 'subscriptions:scan
        {--dry-run : Affiche les actions sans les appliquer}
        {--agence= : Limiter à une agence (id ou slug)}';

    protected $description = 'Rappels de fin d\'abonnement (J-5, J-1, jour J) et rétrogradation des abonnements impayés';

    private bool $dry = false;

    public function handle(): int
    {
        $this->dry  = (bool) $this->option('dry-run');
        $grace      = (int) config('billing.grace_days', 7);
        $now        = now();
        $aujourdhui = $now->copy()->startOfDay();
        $agences    = fn () => Agency::query()
            ->when($this->option('agence'), fn ($q, $a) => $q->where(fn ($w) => $w->where('id', (int) $a)->orWhere('slug', $a)));

        $reminders = $downgraded = $suspended = 0;

        // ── 1. Abonnement payé : J-5, J-1 et le jour même ───────────────────────
        $bientot = $agences()->where('status', Agency::STATUS_ACTIVE)
            ->whereNotNull('next_billing_at')
            ->whereBetween('next_billing_at', [$aujourdhui, $aujourdhui->copy()->addDays(6)])
            ->get();

        foreach ($bientot as $agency) {
            $jours = self::joursAvant($agency->next_billing_at, $aujourdhui);
            $etape = self::etape($jours);
            if ($etape === null || ! $this->premiere($agency, "{$etape}:" . $agency->next_billing_at->toDateString())) {
                continue;
            }
            $this->line("Rappel {$etape} pour {$agency->slug} (fin le " . $agency->next_billing_at->format('d/m/Y') . ')');
            if (! $this->dry) {
                NotificationService::notifyAdmins(
                    type:  'subscription_reminder',
                    title: 'Votre abonnement se termine ' . self::quand($jours, $agency->next_billing_at),
                    body:  "Prolongez-le pour que votre équipe continue à travailler sans interruption. Sans paiement, le compte est suspendu {$grace} jours après la fin.",
                    url:   '/agency/abonnement',
                    data:  ['next_billing_at' => $agency->next_billing_at->toIso8601String(), 'jours' => $jours],
                    agencyId: $agency->id,
                );
                AbonnementMail::envoyer($agency, AbonnementMail::ECHEANCE, null, $jours);
            }
            $reminders++;
        }

        // ── 2. active → past_due (échéance dépassée) ────────────────────────────
        $overdue = $agences()->where('status', Agency::STATUS_ACTIVE)
            ->whereNotNull('next_billing_at')
            ->where('next_billing_at', '<', $now)
            ->get();

        foreach ($overdue as $agency) {
            $this->warn("Rétrogradation active vers past_due, {$agency->slug}");
            if (! $this->dry) {
                $agency->update(['status' => Agency::STATUS_PAST_DUE]);
            }
            $downgraded++;
        }

        // Le retard se dit le lendemain de la fin : le jour même, le rappel « aujourd'hui » vient de partir
        $enRetard = $agences()->where('status', Agency::STATUS_PAST_DUE)
            ->whereNotNull('next_billing_at')
            ->where('next_billing_at', '<', $aujourdhui)
            ->where('next_billing_at', '>=', $now->copy()->subDays($grace))
            ->get();

        foreach ($enRetard as $agency) {
            if (! $this->premiere($agency, 'retard:' . $agency->next_billing_at->toDateString())) {
                continue;
            }
            $this->line("Retard signalé à {$agency->slug}");
            if (! $this->dry) {
                NotificationService::notifyAdmins(
                    type:  'subscription_past_due',
                    title: 'Votre abonnement est terminé depuis le ' . $agency->next_billing_at->format('d/m/Y'),
                    body:  'Vous pouvez encore travailler jusqu\'au ' . $agency->next_billing_at->copy()->addDays($grace)->format('d/m/Y') . '. Après cette date, le compte sera suspendu si l\'abonnement n\'est pas payé.',
                    url:   '/agency/abonnement',
                    agencyId: $agency->id,
                );
                AbonnementMail::envoyer($agency, AbonnementMail::RETARD);
            }
        }

        // ── 3. past_due → suspended (au-delà du délai de grâce) ──────────────────
        $cutoff = $now->copy()->subDays($grace);
        $toSuspend = $agences()->where('status', Agency::STATUS_PAST_DUE)
            ->whereNotNull('next_billing_at')
            ->where('next_billing_at', '<', $cutoff)
            ->get();

        foreach ($toSuspend as $agency) {
            $this->error("Suspension, past_due vers suspended, {$agency->slug}");
            if (! $this->dry) {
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

        // ── 4. Essai gratuit : J-5, J-1 et le jour où il se termine ──────────────
        $essais = $agences()->where('status', Agency::STATUS_TRIAL)
            ->whereNotNull('trial_ends_at')
            // les essais finis depuis longtemps ne reçoivent rien (pas de rattrapage)
            ->whereBetween('trial_ends_at', [$aujourdhui->copy()->subDays(3), $aujourdhui->copy()->addDays(6)])
            ->get();

        foreach ($essais as $agency) {
            $jours = self::joursAvant($agency->trial_ends_at, $aujourdhui);
            $etape = self::etape(max(0, $jours));
            if ($etape === null || ! $this->premiere($agency, "essai-{$etape}:" . $agency->trial_ends_at->toDateString())) {
                continue;
            }
            $fini = $agency->trial_ends_at->isPast();
            $type = $fini ? 'subscription_trial_ended' : 'subscription_trial_ending';
            $this->line(($fini ? 'Essai terminé' : "Fin d'essai {$etape}") . " pour {$agency->slug}");
            if (! $this->dry) {
                NotificationService::notifyAdmins(
                    type:  $type,
                    title: $fini ? 'Votre essai gratuit est terminé' : 'Votre essai gratuit se termine ' . self::quand($jours, $agency->trial_ends_at),
                    body:  $fini
                        ? "Vous pouvez encore tout consulter, mais plus rien enregistrer. Choisissez une formule pour reprendre : vos données sont gardées."
                        : 'Après cette date, vous pourrez consulter vos données mais plus rien enregistrer. Choisissez une formule pour continuer.',
                    url:   '/agency/abonnement',
                    agencyId: $agency->id,
                );
                AbonnementMail::envoyer($agency, $fini ? AbonnementMail::ESSAI_TERMINE : AbonnementMail::ESSAI_BIENTOT_FINI, null, max(0, $jours));
            }
            $reminders++;
        }

        $this->info("=== {$reminders} rappel(s), {$downgraded} past_due, {$suspended} suspension(s)" . ($this->dry ? ' [DRY-RUN]' : '') . '. ===');

        return self::SUCCESS;
    }

    /** Jours entre aujourd'hui et la date de fin : 0 le jour même, négatif après. */
    public static function joursAvant(CarbonInterface $fin, CarbonInterface $aujourdhui): int
    {
        return (int) $aujourdhui->copy()->startOfDay()->diffInDays($fin->copy()->startOfDay(), false);
    }

    /** j5 (de J-5 à J-2, si un matin a manqué), j1 la veille, j0 le jour même. */
    public static function etape(int $jours): ?string
    {
        return match (true) {
            $jours === 0 => 'j0',
            $jours === 1 => 'j1',
            $jours >= 2 && $jours <= 5 => 'j5',
            default => null,
        };
    }

    /** « aujourd'hui », « demain », « dans 5 jours, le 27/01/2027 » */
    public static function quand(int $jours, CarbonInterface $fin): string
    {
        return match (true) {
            $jours <= 0 => "aujourd'hui",
            $jours === 1 => 'demain',
            default => "dans {$jours} jours, le " . $fin->format('d/m/Y'),
        };
    }

    /** Vrai la première fois seulement, pour cette agence et cette clé. */
    private function premiere(Agency $agency, string $cle): bool
    {
        if ($this->dry) {
            return ! DB::table('rappels_abonnement')->where('agency_id', $agency->id)->where('cle', $cle)->exists();
        }

        return DB::table('rappels_abonnement')->insertOrIgnore(['agency_id' => $agency->id, 'cle' => $cle, 'created_at' => now()]) === 1;
    }
}
