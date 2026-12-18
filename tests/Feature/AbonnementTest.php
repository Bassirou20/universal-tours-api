<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Agency;
use App\Models\Notification;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Formules et paiement de l'abonnement côté agence.
 *
 *  - quatre formules : Basic, Pro, Premium, Entreprise (Starter refusée) ;
 *  - lancer un paiement ne change PAS la formule, mais prévient le super-admin ;
 *  - en local (fournisseur factice), la formule ne change qu'après avoir
 *    choisi « paiement réussi » sur l'écran de test ; « annuler » ne change rien ;
 *  - ces routes de test sont fermées avec PayDunya et pour une autre agence ;
 *  - la demande Entreprise prévient le super-admin.
 *
 * Lance avec : php artisan test --filter=AbonnementTest
 */
class AbonnementTest extends TestCase
{
    private int $notifWatermark = 0;
    private int $superAdminId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Mail::fake();
        config(['billing.provider' => 'fake']);

        $this->superAdminId = User::create([
            'agency_id' => null, 'nom' => 'Plateforme', 'prenom' => 'Abonnement',
            'email' => 'sa-' . Str::lower(Str::random(10)) . '@test.local',
            'password' => Hash::make(Str::random(20)), 'role' => User::ROLE_SUPER_ADMIN, 'actif' => true,
        ])->id;
        $this->notifWatermark = (int) (Notification::withoutGlobalScopes()->max('id') ?? 0);
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(string $plan = Agency::PLAN_TRIAL): array
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        $agency = Agency::create([
            'name'          => 'Abo ' . Str::random(4),
            'slug'          => 'abo-' . Str::lower(Str::random(8)),
            'ref_prefix'    => $prefix,
            'plan'          => $plan,
            'status'        => $plan === Agency::PLAN_TRIAL ? Agency::STATUS_TRIAL : Agency::STATUS_ACTIVE,
            'trial_ends_at' => now()->addDays(10),
            'subscribed_at' => $plan === Agency::PLAN_TRIAL ? null : now()->subMonth(),
            'next_billing_at' => $plan === Agency::PLAN_TRIAL ? null : now()->addDays(5),
        ]);
        $owner = User::create([
            'agency_id' => $agency->id, 'nom' => 'Owner', 'prenom' => 'Abo',
            'email' => 'owner-' . Str::lower(Str::random(10)) . '@test.local',
            'password' => Hash::make('password'), 'role' => User::ROLE_OWNER, 'actif' => true,
            'email_verified_at' => now(),
        ]);

        return [$agency, $owner];
    }

    private function alertes(string $type): int
    {
        return Notification::withoutGlobalScopes()
            ->where('id', '>', $this->notifWatermark)
            ->where('type', $type)->whereNull('agency_id')->where('user_id', $this->superAdminId)->count();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function only_three_plans_are_offered(): void
    {
        [$agency, $owner] = $this->agence();
        $this->actingAs($owner, 'sanctum');

        $this->getJson('/api/billing/summary')->assertOk()
            ->assertJsonPath('prices.standard', config('billing.plans.standard'))
            ->assertJsonPath('prices.pro', config('billing.plans.pro'))
            ->assertJsonPath('prices.premium', config('billing.plans.premium'))
            ->assertJsonPath('prices.enterprise', null)
            ->assertJsonMissingPath('prices.starter');

        $this->postJson('/api/billing/checkout', ['plan' => 'starter'])->assertStatus(422);
        $this->postJson('/api/billing/checkout', ['plan' => 'enterprise'])->assertStatus(422)
            ->assertJsonPath('code', 'plan_not_payable');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function starting_a_payment_does_not_change_the_plan_but_alerts_the_platform(): void
    {
        [$agency, $owner] = $this->agence();
        $this->actingAs($owner, 'sanctum');

        $res = $this->postJson('/api/billing/checkout', ['plan' => 'pro'])->assertOk()
            ->assertJsonPath('test', true);
        $ref = $res->json('reference');
        $this->assertSame("/agency/abonnement/paiement-test/{$ref}", $res->json('checkout_url'));

        $agency->refresh();
        $this->assertSame(Agency::PLAN_TRIAL, $agency->plan, 'La formule ne change pas au lancement du paiement');
        $this->assertSame(Agency::STATUS_TRIAL, $agency->status);
        $this->assertSame(1, $this->alertes('subscription_checkout'));
        $this->assertTrue(ActivityLog::withoutGlobalScopes()->where('agency_id', $agency->id)
            ->where('action', 'abonnement')->where('description', 'like', "Paiement de l'abonnement lancé : formule Pro%")->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function test_payment_activates_the_plan_only_when_confirmed_on_the_test_screen(): void
    {
        [$agency, $owner] = $this->agence();
        $this->actingAs($owner, 'sanctum');
        $ref = $this->postJson('/api/billing/checkout', ['plan' => 'standard'])->json('reference');

        $this->getJson("/api/billing/test/{$ref}")->assertOk()
            ->assertJsonPath('formule', 'Basic')
            ->assertJsonPath('amount', config('billing.plans.standard'))
            ->assertJsonPath('status', 'pending');

        $this->postJson("/api/billing/test/{$ref}/payer")->assertOk();

        $agency->refresh();
        $this->assertSame('standard', $agency->plan);
        $this->assertSame(Agency::STATUS_ACTIVE, $agency->status);
        $this->assertSame(SubscriptionPayment::STATUS_PAID, SubscriptionPayment::where('reference', $ref)->value('status'));
        $this->assertSame(1, $this->alertes('new_paid_subscriber'));

        // Déjà payé : on ne peut pas le rejouer.
        $this->postJson("/api/billing/test/{$ref}/payer")->assertStatus(409);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function cancelling_a_test_payment_changes_nothing(): void
    {
        [$agency, $owner] = $this->agence('standard');
        $echeance = $agency->next_billing_at->copy();
        $this->actingAs($owner, 'sanctum');
        $ref = $this->postJson('/api/billing/checkout', ['plan' => 'pro'])->json('reference');

        $this->postJson("/api/billing/test/{$ref}/annuler")->assertOk();

        $agency->refresh();
        $this->assertSame('standard', $agency->plan);
        $this->assertTrue($echeance->equalTo($agency->next_billing_at));
        $this->assertSame(SubscriptionPayment::STATUS_FAILED, SubscriptionPayment::where('reference', $ref)->value('status'));
        $this->assertSame(1, $this->alertes('subscription_payment_failed'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function test_routes_are_closed_with_paydunya_and_for_another_agency(): void
    {
        [, $owner] = $this->agence();
        $this->actingAs($owner, 'sanctum');
        $ref = $this->postJson('/api/billing/checkout', ['plan' => 'standard'])->json('reference');

        // Une autre agence ne voit ni ne confirme ce paiement.
        [, $autre] = $this->agence();
        Tenant::reset();
        $this->actingAs($autre, 'sanctum');
        $this->getJson("/api/billing/test/{$ref}")->assertStatus(404);
        $this->postJson("/api/billing/test/{$ref}/payer")->assertStatus(404);

        // Avec PayDunya, l'écran de test n'existe pas.
        Tenant::reset();
        $this->actingAs($owner, 'sanctum');
        config(['billing.provider' => 'paydunya']);
        $this->postJson("/api/billing/test/{$ref}/payer")->assertStatus(404);

        $this->assertSame(SubscriptionPayment::STATUS_PENDING, SubscriptionPayment::where('reference', $ref)->value('status'));
        $this->assertSame(Agency::PLAN_TRIAL, $owner->agency()->first()->plan);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_old_get_confirmation_link_no_longer_exists(): void
    {
        [, $owner] = $this->agence();
        $this->actingAs($owner, 'sanctum');
        $ref = $this->postJson('/api/billing/checkout', ['plan' => 'standard'])->json('reference');

        $this->get("/api/billing/dev/confirm/{$ref}")->assertStatus(404);
        $this->assertSame(SubscriptionPayment::STATUS_PENDING, SubscriptionPayment::where('reference', $ref)->value('status'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function enterprise_request_alerts_the_platform(): void
    {
        [$agency, $owner] = $this->agence('standard');
        $this->actingAs($owner, 'sanctum');

        $this->postJson('/api/billing/devis-entreprise', ['telephone' => '+221 77 000 00 00', 'message' => 'Cinq agences, besoin d\'une formation.'])
            ->assertStatus(201);

        $notif = Notification::withoutGlobalScopes()->where('id', '>', $this->notifWatermark)
            ->where('type', 'enterprise_request')->whereNull('agency_id')->first();
        $this->assertNotNull($notif, 'Le super-admin doit recevoir la demande Entreprise');
        $this->assertStringContainsString($agency->name, $notif->title);
        $this->assertStringContainsString('+221 77 000 00 00', (string) $notif->body);
        $this->assertTrue(ActivityLog::withoutGlobalScopes()->where('agency_id', $agency->id)
            ->where('action', 'abonnement')->where('description', 'like', '%formule Entreprise%')->exists());
    }
}
