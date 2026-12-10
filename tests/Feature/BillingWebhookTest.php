<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Notification;
use App\Models\SubscriptionPayment;
use App\Services\SubscriptionService;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Tests du webhook public PayDunya — chemin critique (argent).
 *
 * Couvre :
 *   - happy path        : reconfirm completed + bon montant → agence active + paiement payé
 *   - montant insuffisant : reconfirm montant < attendu → paiement failed, agence NON activée
 *   - idempotence       : double webhook → une seule activation (next_billing_at non doublé)
 *   - signature invalide : hash erroné → 401, aucun effet
 *
 * Convention : DB live (pas de RefreshDatabase). On crée une agence jetable
 * + un paiement pending, et on nettoie tout dans tearDown. Aucun appel réseau
 * réel (Http::fake sur la réconfirmation provider).
 *
 * Lance avec : php artisan test --filter=BillingWebhookTest
 */
class BillingWebhookTest extends TestCase
{
    private const MASTER_KEY = 'test_master_key';

    /** id max des notifications avant le test (pour nettoyer les notifs plateforme créées). */
    private int $notifWatermark = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Provider PayDunya en mode test (sandbox) avec une master_key fixe
        // pour des hashs de signature déterministes.
        config([
            'billing.provider'             => 'paydunya',
            'services.paydunya.master_key' => self::MASTER_KEY,
            'services.paydunya.mode'       => 'test',
            // Prix figés pour ces tests (ils portent sur le webhook, pas sur les tarifs).
            'billing.plans.standard'       => 30000,
            'billing.plans.pro'            => 50000,
        ]);

        // Un super-admin pour recevoir les alertes (annulé avec la transaction du test).
        \App\Models\User::create([
            'agency_id' => null, 'nom' => 'Plateforme', 'prenom' => 'Webhook',
            'email' => 'sa-' . Str::lower(Str::random(10)) . '@test.local',
            'password' => bcrypt(Str::random(20)), 'role' => \App\Models\User::ROLE_SUPER_ADMIN, 'actif' => true,
        ]);

        // Aucun email réel pendant les tests (le happy path déclenche
        // l'alerte plateforme « nouvel abonné payé »).
        Mail::fake();

        $this->notifWatermark = (int) (Notification::withoutGlobalScopes()->max('id') ?? 0);
    }

    protected function tearDown(): void
    {
        // DatabaseTransactions (base TestCase) annule les écritures du test ; on remet juste le tenant à zéro.
        Tenant::reset();
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Crée une agence jetable en essai (trial), prête à être activée.
     */
    private function makeAgency(): Agency
    {
        $suffix = strtoupper(Str::random(3));
        $agency = Agency::create([
            'name'          => 'TestWebhook ' . $suffix,
            'slug'          => 'test-webhook-' . Str::lower(Str::random(8)),
            'ref_prefix'    => 'TW' . $suffix[0],
            'plan'          => Agency::PLAN_TRIAL,
            'status'        => Agency::STATUS_TRIAL,
            'trial_ends_at' => now()->addDays(7),
        ]);

        return $agency;
    }

    /**
     * Crée un paiement pending standard (30000 XOF) pour l'agence donnée.
     */
    private function makePendingPayment(Agency $agency, string $token = 'tok_test_123'): SubscriptionPayment
    {
        $payment = SubscriptionService::createPendingPayment(
            agency: $agency,
            plan: 'standard',
            provider: 'paydunya',
        );
        $payment->update(['provider_ref' => $token]);

        return $payment;
    }

    private function validHash(): string
    {
        return hash('sha512', self::MASTER_KEY);
    }

    /**
     * Construit un payload IPN PayDunya signé.
     */
    private function payload(string $reference, string $token, string $status = 'completed', ?int $amount = 30000): array
    {
        $invoice = ['token' => $token];
        if ($amount !== null) {
            $invoice['total_amount'] = $amount;
        }

        return [
            'data' => [
                'hash'        => $this->validHash(),
                'status'      => $status,
                'invoice'     => $invoice,
                'custom_data' => ['reference' => $reference],
            ],
        ];
    }

    /**
     * Mock la réponse de réconfirmation PayDunya (GET confirm/{token}).
     */
    private function fakeReconfirm(string $token, string $reference, string $status = 'completed', int $amount = 30000): void
    {
        Http::fake([
            'app.paydunya.com/*' => Http::response([
                'response_code' => '00',
                'status'        => $status,
                'invoice'       => [
                    'token'        => $token,
                    'total_amount' => $amount,
                    'custom_data'  => ['reference' => $reference],
                ],
            ], 200),
        ]);
    }

    // ── Tests ──────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function webhook_happy_path_activates_agency_and_marks_payment_paid(): void
    {
        $agency  = $this->makeAgency();
        $payment = $this->makePendingPayment($agency, 'tok_happy');
        $this->fakeReconfirm('tok_happy', $payment->reference, 'completed', 30000);

        $res = $this->postJson('/api/billing/webhook/paydunya', $this->payload($payment->reference, 'tok_happy'));

        $res->assertStatus(200)->assertJson(['message' => 'ok']);

        $payment->refresh();
        $agency->refresh();

        $this->assertSame(SubscriptionPayment::STATUS_PAID, $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame(Agency::STATUS_ACTIVE, $agency->status);
        $this->assertSame('standard', $agency->plan);
        $this->assertNotNull($agency->next_billing_at);
        $this->assertTrue($agency->next_billing_at->isFuture(), 'next_billing_at doit être dans le futur');

        // Alerte plateforme : email envoyé + notification in-app pour le super_admin.
        Mail::assertSent(\App\Mail\SubscriptionPaidMail::class);
        $this->assertGreaterThan(
            0,
            Notification::withoutGlobalScopes()
                ->where('id', '>', $this->notifWatermark)
                ->where('type', 'new_paid_subscriber')
                ->whereNull('agency_id')
                ->count(),
            'Une notification plateforme « nouvel abonné payé » doit être créée'
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function webhook_rejects_amount_below_expected_and_does_not_activate(): void
    {
        $agency  = $this->makeAgency();
        $payment = $this->makePendingPayment($agency, 'tok_low');
        // Le provider confirme un montant inférieur (5000 < 30000 attendu).
        $this->fakeReconfirm('tok_low', $payment->reference, 'completed', 5000);

        $res = $this->postJson('/api/billing/webhook/paydunya', $this->payload($payment->reference, 'tok_low', 'completed', 5000));

        $res->assertStatus(200)->assertJson(['message' => 'amount mismatch']);

        $payment->refresh();
        $agency->refresh();

        $this->assertSame(SubscriptionPayment::STATUS_FAILED, $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertSame(Agency::STATUS_TRIAL, $agency->status, "L'agence ne doit PAS être activée sur montant insuffisant");
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function webhook_is_idempotent_on_replay(): void
    {
        $agency  = $this->makeAgency();
        $payment = $this->makePendingPayment($agency, 'tok_idem');
        $this->fakeReconfirm('tok_idem', $payment->reference, 'completed', 30000);

        $body = $this->payload($payment->reference, 'tok_idem');

        // Premier IPN → active
        $this->postJson('/api/billing/webhook/paydunya', $body)->assertStatus(200);
        $agency->refresh();
        $firstBilling = $agency->next_billing_at->copy();

        // Rejeu du même IPN → ne doit RIEN re-prolonger
        $this->postJson('/api/billing/webhook/paydunya', $body)->assertStatus(200);
        $agency->refresh();

        $this->assertTrue(
            $firstBilling->equalTo($agency->next_billing_at),
            'next_billing_at ne doit pas être doublé sur un webhook rejoué'
        );
        $this->assertSame(1, SubscriptionPayment::where('reference', $payment->reference)
            ->where('status', SubscriptionPayment::STATUS_PAID)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function fake_webhook_never_activates_even_with_a_real_reference(): void
    {
        // La faille d'avant : POST /webhook/fake avec la référence d'un paiement
        // lancé suffisait à activer la formule sans rien payer.
        $agency  = $this->makeAgency();
        $payment = $this->makePendingPayment($agency, 'tok_fake');

        $this->postJson('/api/billing/webhook/fake', ['reference' => $payment->reference])
            ->assertStatus(404);

        $payment->refresh();
        $agency->refresh();
        $this->assertSame(SubscriptionPayment::STATUS_PENDING, $payment->status);
        $this->assertSame(Agency::STATUS_TRIAL, $agency->status);
        $this->assertSame(Agency::PLAN_TRIAL, $agency->plan);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function webhook_refuses_a_payment_opened_with_another_provider(): void
    {
        // Paiement de test (factice) : PayDunya ne peut pas le confirmer.
        $agency  = $this->makeAgency();
        $payment = SubscriptionService::createPendingPayment(agency: $agency, plan: 'standard', provider: 'fake');
        $payment->update(['provider_ref' => 'tok_autre']);
        $this->fakeReconfirm('tok_autre', $payment->reference, 'completed', 30000);

        $this->postJson('/api/billing/webhook/paydunya', $this->payload($payment->reference, 'tok_autre'))
            ->assertStatus(422);

        $this->assertSame(SubscriptionPayment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertSame(Agency::STATUS_TRIAL, $agency->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function webhook_is_refused_when_reconfirmed_invoice_belongs_to_another_payment(): void
    {
        $agency  = $this->makeAgency();
        $payment = $this->makePendingPayment($agency, 'tok_croise');
        // PayDunya répond pour une AUTRE référence que celle du paiement.
        $this->fakeReconfirm('tok_croise', 'sub_autre_reference', 'completed', 30000);

        $this->postJson('/api/billing/webhook/paydunya', $this->payload($payment->reference, 'tok_croise'))
            ->assertStatus(200)->assertJson(['message' => 'reference mismatch']);

        $this->assertSame(SubscriptionPayment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertSame(Agency::STATUS_TRIAL, $agency->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function plan_change_after_payment_alerts_the_platform(): void
    {
        // Agence déjà abonnée en Standard qui paie la formule Pro.
        $agency = $this->makeAgency();
        $agency->update(['plan' => 'standard', 'status' => Agency::STATUS_ACTIVE, 'subscribed_at' => now()->subMonth(), 'next_billing_at' => now()->addDays(3)]);
        $payment = SubscriptionService::createPendingPayment(agency: $agency, plan: 'pro', provider: 'paydunya');
        $payment->update(['provider_ref' => 'tok_pro']);
        $this->fakeReconfirm('tok_pro', $payment->reference, 'completed', 50000);

        $this->postJson('/api/billing/webhook/paydunya', $this->payload($payment->reference, 'tok_pro', 'completed', 50000))
            ->assertStatus(200);

        $this->assertSame('pro', $agency->fresh()->plan);
        $this->assertTrue(Notification::withoutGlobalScopes()
            ->where('id', '>', $this->notifWatermark)
            ->where('type', 'subscription_plan_changed')->whereNull('agency_id')->exists(),
            'Le super-admin doit être prévenu du changement de formule');
        $this->assertTrue(\App\Models\ActivityLog::withoutGlobalScopes()
            ->where('agency_id', $agency->id)->where('action', 'abonnement')
            ->where('description', 'like', 'Formule changée après paiement : Standard → Pro%')->exists(),
            'Le changement doit être noté dans le journal de l\'agence');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function cancelled_payment_alerts_the_platform_and_changes_nothing(): void
    {
        $agency  = $this->makeAgency();
        $payment = $this->makePendingPayment($agency, 'tok_annule');
        $this->fakeReconfirm('tok_annule', $payment->reference, 'cancelled', 30000);

        $this->postJson('/api/billing/webhook/paydunya', $this->payload($payment->reference, 'tok_annule', 'cancelled'))
            ->assertStatus(200);

        $this->assertSame(SubscriptionPayment::STATUS_FAILED, $payment->fresh()->status);
        $this->assertSame(Agency::PLAN_TRIAL, $agency->fresh()->plan);
        $this->assertTrue(Notification::withoutGlobalScopes()
            ->where('id', '>', $this->notifWatermark)
            ->where('type', 'subscription_payment_failed')->whereNull('agency_id')->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function webhook_rejects_invalid_signature(): void
    {
        $agency  = $this->makeAgency();
        $payment = $this->makePendingPayment($agency, 'tok_sig');

        $body = $this->payload($payment->reference, 'tok_sig');
        $body['data']['hash'] = 'wrong_hash';

        $res = $this->postJson('/api/billing/webhook/paydunya', $body);

        $res->assertStatus(401);

        $payment->refresh();
        $agency->refresh();
        $this->assertSame(SubscriptionPayment::STATUS_PENDING, $payment->status, 'Paiement intact si signature invalide');
        $this->assertSame(Agency::STATUS_TRIAL, $agency->status);
    }
}
