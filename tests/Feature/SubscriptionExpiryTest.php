<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Tests d'application de l'expiration d'essai (EnsureSubscriptionActive).
 *
 * Stratégie « lecture seule » quand l'essai gratuit est expiré :
 *   - les requêtes GET passent (l'app reste consultable)
 *   - toute MUTATION (POST/PUT/PATCH/DELETE) est bloquée par un 403 `trial_expired`
 *   - sauf les routes whitelistées (billing/*, logout, password/change, profile…)
 *
 * Protège le revenu : empêche de continuer à utiliser le produit gratuitement
 * une fois l'essai terminé, tout en laissant payer.
 *
 * Convention : DB live (pas de RefreshDatabase). Données jetables nettoyées
 * dans tearDown.
 *
 * Lance avec : php artisan test --filter=SubscriptionExpiryTest
 */
class SubscriptionExpiryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
    }

    protected function tearDown(): void
    {
        // DatabaseTransactions (base TestCase) annule les écritures du test ; on remet juste le tenant à zéro.
        Tenant::reset();
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** Authentifie via le guard sanctum (sans Mockery). */
    private function auth(User $user): void
    {
        $this->actingAs($user, 'sanctum');
    }

    /** Génère un ref_prefix (3 car. max, unique) sans collision avec l'existant. */
    private function uniqueRefPrefix(): string
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        return $prefix;
    }

    /** Agence en essai EXPIRÉ (status trial + trial_ends_at dans le passé). */
    private function makeExpiredTrialAgency(): Agency
    {
        $agency = Agency::create([
            'name'          => 'ExpTrial ' . Str::random(4),
            'slug'          => 'exp-trial-' . Str::lower(Str::random(8)),
            'ref_prefix'    => $this->uniqueRefPrefix(),
            'plan'          => Agency::PLAN_TRIAL,
            'status'        => Agency::STATUS_TRIAL,
            'trial_ends_at' => now()->subDay(),
        ]);

        return $agency;
    }

    /** Agence active (abonnement payé) — aucune restriction. */
    private function makeActiveAgency(): Agency
    {
        $agency = Agency::create([
            'name'            => 'ActiveAg ' . Str::random(4),
            'slug'            => 'active-ag-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $this->uniqueRefPrefix(),
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);

        return $agency;
    }

    /** Agence payante ÉCHUE : next_billing_at + grâce dépassé, statut pas encore basculé. */
    private function makeOverduePaidAgency(): Agency
    {
        $grace = (int) config('billing.grace_days', 7);

        return Agency::create([
            'name'            => 'OverdueAg ' . Str::random(4),
            'slug'            => 'overdue-ag-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $this->uniqueRefPrefix(),
            'plan'            => Agency::PLAN_STANDARD,
            // Statut encore "active" : on simule le cas où le cron subscriptions:scan
            // n'a PAS tourné. Le middleware doit bloquer quand même.
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->subDays($grace + 1),
        ]);
    }

    /** Agence payante en retard mais DANS la période de grâce (accès maintenu). */
    private function makeWithinGraceAgency(): Agency
    {
        return Agency::create([
            'name'            => 'GraceAg ' . Str::random(4),
            'slug'            => 'grace-ag-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $this->uniqueRefPrefix(),
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_PAST_DUE,
            'next_billing_at' => now()->subDay(), // 1 jour de retard < grâce (7j)
        ]);
    }

    private function makeOwner(int $agencyId): User
    {
        $user = User::create([
            'agency_id' => $agencyId,
            'nom'       => 'Owner',
            'prenom'    => 'Sub',
            'email'     => 'owner-' . Str::lower(Str::random(10)) . '@test.local',
            'password'  => Hash::make('password'),
            'role'      => User::ROLE_OWNER,
            'actif'     => true,
        ]);

        return $user;
    }

    private function makeClient(int $agencyId): Client
    {
        Tenant::set($agencyId, false);
        $client = Client::create([
            'nom'    => 'Cli',
            'prenom' => 'Sub',
            'email'  => 'cli-' . Str::lower(Str::random(10)) . '@test.local',
        ]);
        Tenant::reset();

        return $client;
    }

    // ── Essai expiré : lecture autorisée ─────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function expired_trial_still_allows_reads(): void
    {
        $agency = $this->makeExpiredTrialAgency();
        $owner  = $this->makeOwner($agency->id);

        $this->auth($owner);
        $this->getJson('/api/clients')->assertStatus(200);
    }

    // ── Essai expiré : mutations bloquées (403 trial_expired) ────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function expired_trial_blocks_create(): void
    {
        $agency = $this->makeExpiredTrialAgency();
        $owner  = $this->makeOwner($agency->id);

        $this->auth($owner);
        $this->postJson('/api/clients', [
            'nom'   => 'Nouveau',
            'email' => 'blocked-' . Str::lower(Str::random(8)) . '@test.local',
        ])
            ->assertStatus(403)
            ->assertJson(['code' => 'trial_expired']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function expired_trial_blocks_update(): void
    {
        $agency = $this->makeExpiredTrialAgency();
        $owner  = $this->makeOwner($agency->id);
        $client = $this->makeClient($agency->id);

        $this->auth($owner);
        $this->putJson("/api/clients/{$client->id}", ['nom' => 'Modifié'])
            ->assertStatus(403)
            ->assertJson(['code' => 'trial_expired']);

        $fresh = Client::withoutGlobalScopes()->find($client->id);
        $this->assertSame('Cli', $fresh->nom, "Le client ne doit pas être modifié quand l'essai est expiré");
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function expired_trial_blocks_delete(): void
    {
        $agency = $this->makeExpiredTrialAgency();
        $owner  = $this->makeOwner($agency->id);
        $client = $this->makeClient($agency->id);

        $this->auth($owner);
        $this->deleteJson("/api/clients/{$client->id}")
            ->assertStatus(403)
            ->assertJson(['code' => 'trial_expired']);

        $stillThere = Client::withoutGlobalScopes()->whereNull('deleted_at')->find($client->id);
        $this->assertNotNull($stillThere, "Le client ne doit pas être supprimé quand l'essai est expiré");
    }

    // ── Essai expiré : routes whitelistées toujours accessibles ──────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function expired_trial_allows_billing_checkout(): void
    {
        $agency = $this->makeExpiredTrialAgency();
        $owner  = $this->makeOwner($agency->id);

        $this->auth($owner);
        // Le paiement DOIT rester possible même essai expiré (sinon impossible de
        // se réabonner). On ne vérifie pas le succès métier, seulement que le
        // middleware d'abonnement n'a PAS bloqué avec `trial_expired`.
        $res = $this->postJson('/api/billing/checkout', []);

        $this->assertNotSame('trial_expired', $res->json('code'),
            'La route billing/* ne doit jamais être bloquée par trial_expired');
    }

    // ── Agence active : aucune restriction ───────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function active_agency_allows_mutations(): void
    {
        $agency = $this->makeActiveAgency();
        $owner  = $this->makeOwner($agency->id);

        $this->auth($owner);
        $res = $this->postJson('/api/clients', [
            'nom'   => 'Actif',
            'email' => 'active-' . Str::lower(Str::random(8)) . '@test.local',
        ])->assertStatus(201);
    }

    // ── Abonnement payant échu (filet indépendant du cron) ───────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function overdue_paid_subscription_blocks_mutations(): void
    {
        $agency = $this->makeOverduePaidAgency();
        $owner  = $this->makeOwner($agency->id);

        $this->auth($owner);
        $this->postJson('/api/clients', [
            'nom'   => 'Bloqué',
            'email' => 'overdue-' . Str::lower(Str::random(8)) . '@test.local',
        ])
            ->assertStatus(403)
            ->assertJson(['code' => 'subscription_expired']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function overdue_paid_subscription_still_allows_reads(): void
    {
        $agency = $this->makeOverduePaidAgency();
        $owner  = $this->makeOwner($agency->id);

        $this->auth($owner);
        $this->getJson('/api/clients')->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function past_due_within_grace_allows_mutations(): void
    {
        $agency = $this->makeWithinGraceAgency();
        $owner  = $this->makeOwner($agency->id);

        $this->auth($owner);
        $this->postJson('/api/clients', [
            'nom'   => 'Grace',
            'email' => 'grace-' . Str::lower(Str::random(8)) . '@test.local',
        ])->assertStatus(201);
    }
}
