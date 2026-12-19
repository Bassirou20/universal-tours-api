<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Payments\FakePaymentService;
use App\Services\Payments\PaydunyaService;
use App\Services\Payments\PaymentProvider;
use App\Services\SubscriptionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Billing — souscription/renouvellement de l'abonnement plateforme (agence → SaaS).
 *
 * Endpoints authentifiés (owner/admin de l'agence courante) :
 *   GET  /api/billing/summary                 → état de l'abonnement + tarifs
 *   GET  /api/billing/payments                → historique des paiements de l'agence
 *   POST /api/billing/checkout                → crée une intention de paiement + URL provider
 *   POST /api/billing/devis-entreprise        → demande de devis Entreprise (prévient la plateforme)
 *   GET  /api/billing/test/{reference}        → paiement de test (local uniquement)
 *   POST /api/billing/test/{reference}/payer  → simule un paiement réussi (local uniquement)
 *   POST /api/billing/test/{reference}/annuler→ simule un échec (local uniquement)
 *
 * Endpoint public (appelé par le provider) :
 *   POST /api/billing/webhook/{provider}      → PayDunya seulement
 *
 * Règle : une formule ne change QUE sur un paiement confirmé (webhook PayDunya
 * réconfirmé côté serveur, ou choix explicite sur l'écran de test en local),
 * ou par la plateforme (super-admin).
 */
class BillingController extends Controller
{
    /** Seuls ces fournisseurs ont un webhook : le factice n'en a pas. */
    private const PROVIDERS_WEBHOOK = ['paydunya'];

    /**
     * État de l'abonnement de l'agence courante + tarifs disponibles.
     */
    public function summary(Request $request)
    {
        $agency = current_agency();
        abort_unless($agency instanceof Agency, 403);

        return response()->json([
            'plan'            => $agency->plan,
            'status'          => $agency->status,
            'subscribed_at'   => optional($agency->subscribed_at)->toIso8601String(),
            'next_billing_at' => optional($agency->next_billing_at)->toIso8601String(),
            'trial_ends_at'   => optional($agency->trial_ends_at)->toIso8601String(),
            'currency'        => SubscriptionService::currency(),
            'cycle_months'    => SubscriptionService::cycleMonths(),
            'prices'          => config('billing.plans'),
            'provider'        => config('billing.provider'),
            'test_mode'       => SubscriptionService::modeTest(),
        ]);
    }

    /**
     * Historique des paiements d'abonnement de l'agence courante.
     */
    public function history(Request $request)
    {
        $agency = current_agency();
        abort_unless($agency instanceof Agency, 403);

        $payments = SubscriptionPayment::where('agency_id', $agency->id)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        return response()->json(['data' => $payments]);
    }

    /**
     * Crée une intention de paiement et renvoie l'URL de paiement du provider.
     * La formule de l'agence ne change PAS ici : seulement une fois le paiement reçu.
     */
    public function checkout(Request $request)
    {
        $agency = current_agency();
        abort_unless($agency instanceof Agency, 403);

        // Seuls owner/admin peuvent engager un paiement.
        $user = $request->user();
        abort_unless($user && in_array($user->role, [User::ROLE_OWNER, User::ROLE_ADMIN], true), 403,
            "Seul le propriétaire ou un administrateur peut gérer l'abonnement.");

        $data = $request->validate([
            'plan' => 'required|in:' . implode(',', SubscriptionService::formulesProposees()),
        ], [
            'plan.in' => "Cette formule n'est pas proposée.",
        ]);

        if (! SubscriptionService::isPayablePlan($data['plan'])) {
            return response()->json([
                'code'    => 'plan_not_payable',
                'message' => 'La formule ' . SubscriptionService::nom($data['plan']) . ' se souscrit sur devis. Contactez-nous.',
            ], 422);
        }

        $providerName = config('billing.provider');

        // Le fournisseur factice ne doit jamais servir en production : on refuse
        // plutôt que d'ouvrir un écran de paiement qui ne mènerait nulle part.
        if ($providerName === 'fake' && app()->isProduction()) {
            Log::error('Billing checkout: BILLING_PROVIDER=fake en production, paiement refusé', ['agency' => $agency->id]);
            return response()->json([
                'code'    => 'payment_unavailable',
                'message' => "Le paiement en ligne est momentanément indisponible. Contactez-nous pour souscrire.",
            ], 503);
        }

        $payment = SubscriptionService::createPendingPayment(
            agency: $agency,
            plan: $data['plan'],
            provider: $providerName,
            initiatedBy: $user->id,
        );

        try {
            $checkout = $this->provider($providerName)->createCheckout($payment, $agency);
        } catch (\Throwable $e) {
            Log::error('Billing checkout error', ['agency' => $agency->id, 'error' => $e->getMessage()]);
            SubscriptionService::marquerEchec($payment, "Le fournisseur de paiement n'a pas pu ouvrir le paiement", ['error' => $e->getMessage()]);
            return response()->json([
                'code'    => 'checkout_failed',
                'message' => "Impossible d'initier le paiement pour le moment. Réessayez ou contactez-nous.",
            ], 502);
        }

        $payment->update(['provider_ref' => $checkout['token']]);
        SubscriptionService::paiementLance($payment, $agency);

        return response()->json([
            'reference'    => $payment->reference,
            'checkout_url' => $checkout['url'],
            'test'         => $providerName === 'fake',
        ]);
    }

    /**
     * Demande de devis pour la formule Entreprise : prévient la plateforme
     * (cloche du super-admin) et laisse une ligne dans le journal de l'agence.
     */
    public function demandeEntreprise(Request $request)
    {
        $agency = current_agency();
        abort_unless($agency instanceof Agency, 403);

        $data = $request->validate([
            'telephone' => ['nullable', 'string', 'max:50', \App\Support\Saisie::TELEPHONE],
            'message'   => 'nullable|string|max:1000',
        ]);

        SubscriptionService::demandeEntreprise(
            agency: $agency,
            userId: $request->user()?->id,
            message: $data['message'] ?? null,
            telephone: $data['telephone'] ?? null,
        );

        return response()->json([
            'message' => 'Demande envoyée. Notre équipe vous recontacte rapidement.',
        ], 201);
    }

    /**
     * Webhook provider (PUBLIC). Confirme un paiement et active l'agence.
     *
     * Renvoie toujours 200 si la requête est traitée (même si déjà traitée),
     * pour éviter que le provider ne rejoue indéfiniment.
     */
    public function webhook(Request $request, string $provider)
    {
        // Le fournisseur factice n'a pas de webhook : sans cette garde, un appel
        // à /webhook/fake avec une référence suffisait à activer une formule.
        if (! in_array($provider, self::PROVIDERS_WEBHOOK, true)) {
            Log::warning('Billing webhook: fournisseur refusé', ['provider' => $provider, 'ip' => $request->ip()]);
            return response()->json(['message' => 'unknown provider'], 404);
        }

        $payload = $request->all();
        $service = $this->provider($provider);

        if (! $service->verifyWebhook($payload)) {
            Log::warning('Billing webhook: signature invalide', ['provider' => $provider]);
            return response()->json(['message' => 'invalid signature'], 401);
        }

        $parsed = $service->parseWebhook($payload);

        if (! $parsed['reference']) {
            Log::warning('Billing webhook: référence manquante', ['provider' => $provider, 'parsed' => $parsed]);
            return response()->json(['message' => 'missing reference'], 422);
        }

        $payment = SubscriptionPayment::where('reference', $parsed['reference'])->first();
        if (! $payment) {
            Log::warning('Billing webhook: paiement introuvable', ['reference' => $parsed['reference']]);
            return response()->json(['message' => 'payment not found'], 404);
        }

        // Le paiement doit avoir été ouvert chez CE fournisseur.
        if ($payment->provider !== $provider) {
            Log::warning('Billing webhook: fournisseur différent du paiement', [
                'reference' => $payment->reference,
                'provider'  => $provider,
                'attendu'   => $payment->provider,
            ]);
            return response()->json(['message' => 'provider mismatch'], 422);
        }

        // Réconfirmation serveur : on interroge le provider pour obtenir le statut
        // AUTORITATIF (au lieu de ne faire confiance qu'au payload IPN), avec le
        // token stocké au checkout.
        $token = $payment->provider_ref ?: ($parsed['provider_ref'] ?? null);
        $authoritative = $service->reconfirm($token);
        if ($authoritative !== null) {
            // La facture réconfirmée doit être celle de ce paiement.
            if (! empty($authoritative['reference']) && $authoritative['reference'] !== $payment->reference) {
                Log::warning('Billing webhook: la facture réconfirmée ne correspond pas au paiement', [
                    'reference' => $payment->reference,
                    'reconfirm' => $authoritative['reference'],
                ]);
                return response()->json(['message' => 'reference mismatch'], 200);
            }
            $parsed['paid']   = $authoritative['paid'];
            $parsed['status'] = $authoritative['status'] ?? $parsed['status'];
            if ($authoritative['amount'] !== null) {
                $parsed['amount'] = $authoritative['amount'];
            }
            if (! empty($authoritative['provider_ref'])) {
                $parsed['provider_ref'] = $authoritative['provider_ref'];
            }
        }

        if ($parsed['paid']) {
            // Anti-spoof : on n'active QUE sur réconfirmation serveur autoritative.
            // La signature PayDunya est un hash statique de la master key
            // (rejouable) ; si la réconfirmation n'a pas pu confirmer le paiement,
            // il reste 'pending' (réconciliable plus tard).
            if ($authoritative === null) {
                Log::warning('Billing webhook: paiement non réconfirmé côté serveur, activation refusée', [
                    'reference' => $payment->reference,
                    'provider'  => $provider,
                ]);
                return response()->json(['message' => 'awaiting server confirmation'], 200);
            }

            // Le montant payé doit couvrir le montant attendu. Tolérance 0.
            $expected = (int) $payment->amount;
            $paidAmount = $parsed['amount'] ?? null;
            if ($paidAmount !== null && $expected > 0 && $paidAmount < $expected) {
                Log::warning('Billing webhook: montant insuffisant', [
                    'reference' => $payment->reference,
                    'expected'  => $expected,
                    'paid'      => $paidAmount,
                ]);
                SubscriptionService::marquerEchec(
                    $payment,
                    'Montant payé insuffisant : ' . SubscriptionService::montant($paidAmount, $payment->currency)
                        . ' au lieu de ' . SubscriptionService::montant($expected, $payment->currency),
                    ['ipn' => $payload, 'amount_mismatch' => true, 'expected' => $expected, 'paid' => $paidAmount],
                );
                // 200 : on a bien traité l'IPN (inutile que le provider rejoue).
                return response()->json(['message' => 'amount mismatch'], 200);
            }

            SubscriptionService::markPaidAndActivate(
                payment: $payment,
                meta: $payload,
                providerRef: $parsed['provider_ref'],
            );
        } elseif (in_array($parsed['status'], ['cancelled', 'canceled', 'failed'], true)) {
            SubscriptionService::marquerEchec(
                $payment,
                $parsed['status'] === 'failed' ? 'Paiement refusé par le fournisseur' : 'Paiement annulé',
                ['ipn' => $payload],
            );
        }

        return response()->json(['message' => 'ok']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Paiement de test (local uniquement, fournisseur factice)
    // ─────────────────────────────────────────────────────────────────────────

    /** Détail d'un paiement de test de l'agence courante. */
    public function paiementTest(Request $request, string $reference)
    {
        $payment = $this->paiementDeTest($reference);

        return response()->json([
            'reference'      => $payment->reference,
            'plan'           => $payment->plan,
            'formule'        => SubscriptionService::nom($payment->plan),
            'amount'         => (int) $payment->amount,
            'currency'       => $payment->currency,
            'cycle_months'   => (int) $payment->cycle_months,
            'status'         => $payment->status,
            'formule_actuelle' => SubscriptionService::nom(current_agency()?->plan),
            'created_at'     => optional($payment->created_at)->toIso8601String(),
        ]);
    }

    /** Simule un paiement réussi : la formule change maintenant, pas avant. */
    public function payerTest(Request $request, string $reference)
    {
        $payment = $this->paiementDeTest($reference);
        abort_unless($payment->status === SubscriptionPayment::STATUS_PENDING, 409, 'Ce paiement de test est déjà terminé.');

        SubscriptionService::markPaidAndActivate(
            payment: $payment,
            meta: ['test' => true, 'confirme_par' => $request->user()?->id, 'confirme_le' => now()->toIso8601String()],
            providerRef: 'fake_' . $payment->reference,
        );

        return response()->json(['message' => 'Paiement de test réussi : formule activée.', 'status' => 'paid']);
    }

    /** Simule un paiement qui n'aboutit pas : rien ne change. */
    public function annulerTest(Request $request, string $reference)
    {
        $payment = $this->paiementDeTest($reference);
        abort_unless($payment->status === SubscriptionPayment::STATUS_PENDING, 409, 'Ce paiement de test est déjà terminé.');

        SubscriptionService::marquerEchec($payment, 'Paiement de test annulé', ['test' => true]);

        return response()->json(['message' => 'Paiement de test annulé : rien n’a changé.', 'status' => 'failed']);
    }

    /**
     * Paiement factice de l'agence courante, seulement en mode test.
     * 404 sinon (production, PayDunya, autre agence) : la route « n'existe pas ».
     */
    private function paiementDeTest(string $reference): SubscriptionPayment
    {
        abort_unless(SubscriptionService::modeTest(), 404);

        $agency = current_agency();
        abort_unless($agency instanceof Agency, 404);

        $payment = SubscriptionPayment::where('reference', $reference)
            ->where('agency_id', $agency->id)
            ->where('provider', SubscriptionPayment::PROVIDER_FAKE)
            ->first();
        abort_unless($payment, 404);

        return $payment;
    }

    /**
     * Résout le service provider à partir de son nom.
     */
    private function provider(string $name): PaymentProvider
    {
        return match ($name) {
            'paydunya' => app(PaydunyaService::class),
            'fake'     => app(FakePaymentService::class),
            default    => abort(400, "Provider de paiement non supporté : {$name}"),
        };
    }
}
