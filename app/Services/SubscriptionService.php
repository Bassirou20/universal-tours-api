<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Agency;
use App\Models\SubscriptionPayment;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Logique métier centrale de l'abonnement plateforme (flux agence → SaaS).
 *
 * Utilisé par :
 *  - SuperAdminController::extendSubscription (extension manuelle)
 *  - BillingController (paiement lancé, webhook PayDunya, paiement de test en local)
 *  - Scheduler : SubscriptionScanCommand (rétrogradation / rappels)
 *
 * Toutes les méthodes sont hors-tenant (manipulent une Agency explicite).
 *
 * Chaque étape d'un paiement (lancé, reçu, échoué) prévient le super-admin
 * (cloche) et laisse une ligne « abonnement » dans le journal de l'agence.
 */
class SubscriptionService
{
    /** Code d'action des lignes du journal liées à l'abonnement. */
    public const ACTION_JOURNAL = 'abonnement';

    /** Noms affichés des formules (y compris l'ancienne formule Starter, pour l'historique). */
    public const NOMS = [
        'trial'      => 'Essai gratuit',
        'starter'    => 'Starter',
        'standard'   => 'Basic',
        'pro'        => 'Pro',
        'premium'    => 'Premium',
        'enterprise' => 'Entreprise',
    ];

    /**
     * Prix mensuel d'une formule (en devise de facturation), ou null si sur devis.
     */
    public static function priceFor(string $plan): ?int
    {
        $plans = config('billing.plans', []);
        return $plans[$plan] ?? null;
    }

    public static function isPayablePlan(string $plan): bool
    {
        return self::priceFor($plan) !== null;
    }

    /** Formules qu'une agence peut choisir (payables en ligne ou sur devis). */
    public static function formulesProposees(): array
    {
        return array_keys(config('billing.plans', []));
    }

    public static function nom(?string $plan): string
    {
        return self::NOMS[$plan] ?? ucfirst((string) $plan);
    }

    public static function currency(): string
    {
        return config('billing.currency', 'XOF');
    }

    public static function cycleMonths(): int
    {
        return max(1, (int) config('billing.cycle_months', 1));
    }

    /**
     * Mode « paiement de test » : uniquement hors production et avec le
     * fournisseur factice. Aucun argent ne circule ; l'écran de test
     * demande explicitement de simuler la réussite ou l'échec.
     */
    public static function modeTest(): bool
    {
        return config('billing.provider') === 'fake' && ! app()->isProduction();
    }

    public static function montant(int $montant, ?string $devise = null): string
    {
        return number_format($montant, 0, ',', ' ') . ' ' . ($devise ?? self::currency());
    }

    /**
     * Crée une intention de paiement (statut pending) avec une référence unique.
     */
    public static function createPendingPayment(
        Agency $agency,
        string $plan,
        string $provider,
        ?int $initiatedBy = null,
        ?int $cycleMonths = null,
    ): SubscriptionPayment {
        $cycleMonths = $cycleMonths ?? self::cycleMonths();
        $amount = self::priceFor($plan);

        return SubscriptionPayment::create([
            'agency_id'    => $agency->id,
            'plan'         => $plan,
            'amount'       => ($amount ?? 0) * $cycleMonths,
            'currency'     => self::currency(),
            'cycle_months' => $cycleMonths,
            'provider'     => $provider,
            'reference'    => self::generateReference(),
            'status'       => SubscriptionPayment::STATUS_PENDING,
            'initiated_by' => $initiatedBy,
        ]);
    }

    /**
     * Le paiement vient d'être lancé (l'agence part vers l'écran de paiement).
     */
    public static function paiementLance(SubscriptionPayment $payment, Agency $agency): void
    {
        $formule = self::nom($payment->plan);
        $montant = self::montant((int) $payment->amount, $payment->currency);
        $test = $payment->provider === SubscriptionPayment::PROVIDER_FAKE ? ' (paiement de test)' : '';

        self::journal($agency, "Paiement de l'abonnement lancé : formule {$formule}, {$montant}{$test}", $payment, $payment->initiated_by);
        self::alerterPlateforme(
            type: 'subscription_checkout',
            title: "Paiement lancé : {$agency->name}",
            body: "Formule {$formule}, {$montant}{$test}. " . self::changementDeFormule($agency, $payment->plan),
            agency: $agency,
            payment: $payment,
        );
    }

    /**
     * Marque un paiement comme confirmé et active/prolonge l'agence.
     * Idempotent : si le paiement est déjà 'paid', ne fait rien.
     */
    public static function markPaidAndActivate(
        SubscriptionPayment $payment,
        ?array $meta = null,
        ?string $providerRef = null,
    ): void {
        if ($payment->isPaid()) {
            return; // idempotence (webhook rejoué)
        }

        $payment->status       = SubscriptionPayment::STATUS_PAID;
        $payment->paid_at      = now();
        if ($providerRef) $payment->provider_ref = $providerRef;
        if ($meta !== null) $payment->meta = $meta;
        $payment->save();

        $agency = $payment->agency;
        if (! $agency) {
            return;
        }

        // Première conversion essai → payant (subscribed_at encore nul avant activation).
        $isFirstSubscription = $agency->subscribed_at === null;
        $ancienneFormule = $agency->plan;

        self::activate($agency, $payment->plan, $payment->cycle_months);
        $agency = $agency->fresh();

        $formule = self::nom($payment->plan);
        $montant = self::montant((int) $payment->amount, $payment->currency);
        $echeance = optional($agency->next_billing_at)->format('d/m/Y');
        $test = $payment->provider === SubscriptionPayment::PROVIDER_FAKE ? ' (paiement de test)' : '';

        if ($isFirstSubscription) {
            $type = 'new_paid_subscriber';
            $titre = "Nouvel abonnement payé : {$agency->name}";
            $phrase = "Abonnement payé : formule {$formule}, {$montant}{$test}, actif jusqu'au {$echeance}";
        } elseif ($ancienneFormule !== $payment->plan) {
            $type = 'subscription_plan_changed';
            $titre = "Changement de formule : {$agency->name}";
            $phrase = 'Formule changée après paiement : ' . self::nom($ancienneFormule) . " → {$formule}, {$montant}{$test}, active jusqu'au {$echeance}";
        } else {
            $type = 'subscription_renewed';
            $titre = "Abonnement renouvelé : {$agency->name}";
            $phrase = "Abonnement renouvelé : formule {$formule}, {$montant}{$test}, actif jusqu'au {$echeance}";
        }

        self::journal(
            $agency,
            $phrase,
            $payment,
            $payment->initiated_by,
            $ancienneFormule !== $payment->plan ? ['formule' => ['avant' => self::nom($ancienneFormule), 'apres' => $formule]] : null,
        );
        self::alerterPlateforme(type: $type, title: $titre, body: $phrase . '.', agency: $agency, payment: $payment);

        if ($isFirstSubscription) {
            self::envoyerEmailPremierAbonnement($agency, $payment);
        }

        // Reçu au propriétaire de l'agence, après la réponse (le paiement est déjà enregistré)
        $agencePayee = $agency;
        defer(fn () => \App\Mail\AbonnementMail::envoyer($agencePayee, \App\Mail\AbonnementMail::RECU, $payment->fresh()));
    }

    /**
     * Le paiement a échoué ou a été annulé : rien n'est activé.
     * Idempotent : un paiement déjà payé ou déjà en échec n'est pas retouché.
     */
    public static function marquerEchec(SubscriptionPayment $payment, string $raison, ?array $meta = null): void
    {
        if ($payment->isPaid() || $payment->status === SubscriptionPayment::STATUS_FAILED) {
            return;
        }

        $payment->update([
            'status' => SubscriptionPayment::STATUS_FAILED,
            'meta'   => array_merge((array) $payment->meta, (array) $meta, ['raison' => $raison]),
        ]);

        $agency = $payment->agency;
        if (! $agency) {
            return;
        }

        $formule = self::nom($payment->plan);
        $montant = self::montant((int) $payment->amount, $payment->currency);

        self::journal($agency, "Paiement de l'abonnement non abouti : formule {$formule}, {$montant} ({$raison})", $payment, $payment->initiated_by);
        self::alerterPlateforme(
            type: 'subscription_payment_failed',
            title: "Paiement non abouti : {$agency->name}",
            body: "Formule {$formule}, {$montant}. {$raison}. Rien n'a été activé.",
            agency: $agency,
            payment: $payment,
        );
    }

    /**
     * Une agence demande un devis pour la formule Entreprise.
     */
    public static function demandeEntreprise(Agency $agency, ?int $userId, ?string $message, ?string $telephone): void
    {
        $details = array_filter([
            $telephone ? "Téléphone : {$telephone}" : null,
            $message ? 'Message : ' . Str::limit(trim($message), 300) : null,
        ]);

        self::journal($agency, 'Demande de devis pour la formule Entreprise envoyée à la plateforme', null, $userId);
        self::alerterPlateforme(
            type: 'enterprise_request',
            title: "Demande Entreprise : {$agency->name}",
            body: 'Formule actuelle : ' . self::nom($agency->plan) . '.' . ($details ? ' ' . implode('. ', $details) . '.' : ''),
            agency: $agency,
            url: '/super-admin/agencies?agence=' . $agency->id,
            data: ['telephone' => $telephone, 'message' => $message],
        );
    }

    /**
     * Ligne du journal d'activité de l'agence. agency_id explicite : le webhook
     * et le super-admin n'ont pas d'agence courante (ActivityLog::record les ignorerait).
     */
    public static function journal(Agency $agency, string $description, ?SubscriptionPayment $payment = null, ?int $userId = null, ?array $changes = null): void
    {
        try {
            ActivityLog::create([
                'agency_id'   => $agency->id,
                'user_id'     => auth()->id() ?? $userId,
                'action'      => self::ACTION_JOURNAL,
                'model_type'  => $payment ? 'SubscriptionPayment' : null,
                'model_id'    => $payment?->id,
                'description' => mb_substr($description, 0, 255),
                'changes'     => $changes,
                'ip_address'  => request()?->ip(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Journal abonnement non écrit', ['agency_id' => $agency->id, 'error' => $e->getMessage()]);
        }
    }

    /** Dit si le paiement lancé change la formule de l'agence. */
    private static function changementDeFormule(Agency $agency, string $plan): string
    {
        if ($agency->plan === $plan) {
            return 'Même formule (renouvellement).';
        }
        return 'Formule actuelle : ' . self::nom($agency->plan) . '. Elle ne change qu’une fois le paiement reçu.';
    }

    /**
     * Cloche du super-admin. Best-effort : n'interrompt jamais le flux de paiement.
     */
    private static function alerterPlateforme(
        string $type,
        string $title,
        string $body,
        Agency $agency,
        ?SubscriptionPayment $payment = null,
        ?string $url = null,
        array $data = [],
    ): void {
        try {
            NotificationService::notifySuperAdmins(
                type: $type,
                title: $title,
                body: $body,
                url: $url ?? '/super-admin/revenue',
                data: array_merge($data, array_filter([
                    'agency_id'  => $agency->id,
                    'payment_id' => $payment?->id,
                    'plan'       => $payment?->plan,
                ])),
            );
        } catch (\Throwable $e) {
            Log::warning("notifySuperAdmins ({$type}) failed", ['error' => $e->getMessage()]);
        }
    }

    /**
     * E-mail aux super-admins (et à l'adresse plateforme) lors de la première
     * conversion essai → payant. Best-effort.
     */
    private static function envoyerEmailPremierAbonnement(Agency $agency, SubscriptionPayment $payment): void
    {
        try {
            $recipients = \App\Models\User::where('role', \App\Models\User::ROLE_SUPER_ADMIN)
                ->pluck('email')->filter()->all();

            if ($platformEmail = config('services.platform.alert_email')) {
                $recipients[] = $platformEmail;
            }
            $recipients = array_values(array_unique($recipients));

            if (! empty($recipients)) {
                defer(function () use ($recipients, $agency, $payment) {
                    try {
                        \Illuminate\Support\Facades\Mail::to($recipients)->send(new \App\Mail\SubscriptionPaidMail($agency, $payment));
                    } catch (\Throwable $e) {
                        Log::warning('SubscriptionPaidMail failed', ['agency_id' => $agency->id, 'error' => $e->getMessage()]);
                    }
                });
            }
        } catch (\Throwable $e) {
            Log::warning('SubscriptionPaidMail failed', ['agency_id' => $agency->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Active / prolonge un abonnement.
     *
     * - status → active
     * - subscribed_at → fixé au premier paiement uniquement
     * - next_billing_at → prolongé de N mois à partir de la date d'échéance
     *   courante si elle est dans le futur (renouvellement anticipé sans perte),
     *   sinon à partir de maintenant.
     */
    public static function activate(Agency $agency, string $plan, ?int $cycleMonths = null): Agency
    {
        $cycleMonths = $cycleMonths ?? self::cycleMonths();

        $base = $agency->next_billing_at instanceof Carbon && $agency->next_billing_at->isFuture()
            ? $agency->next_billing_at->copy()
            : now();

        $agency->plan            = $plan;
        $agency->status          = Agency::STATUS_ACTIVE;
        $agency->subscribed_at   = $agency->subscribed_at ?? now();
        $agency->next_billing_at = $base->addMonths($cycleMonths);
        $agency->save();

        return $agency;
    }

    private static function generateReference(): string
    {
        return 'sub_' . now()->format('Ymd') . '_' . Str::lower(Str::random(16));
    }
}
