<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Enforcement « accès selon la formule » (plan-based gating).
 *
 * Deux garde-fous sont vérifiés ici, alignés sur config/billing.php :
 *
 *   1. Quota d'utilisateurs (max_users) — UserController::store renvoie
 *      403 { code: user_limit_reached } quand l'agence a atteint son quota
 *      de sièges ACTIFS. Standard = 10, Pro = illimité.
 *
 *   2. Modules premium (suppliers_expenses) — le middleware plan: bloque
 *      l'accès aux routes fournisseurs/dépenses avec
 *      403 { code: feature_not_in_plan } pour les formules qui n'incluent
 *      pas le module (formule inconnue : repli le plus restrictif), et laisse
 *      passer celles qui l'incluent (Standard, Pro, Entreprise).
 *
 * Convention : DB live + DatabaseTransactions (base TestCase). Tenant remis
 * à zéro autour de chaque test.
 *
 * Lance avec : php artisan test --filter=PlanLimitsTest
 */
class PlanLimitsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function uniqueRefPrefix(): string
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        return $prefix;
    }

    /** Agence active (abonnement payé) sur la formule donnée. */
    private function makeAgency(string $plan): Agency
    {
        return Agency::create([
            'name'            => 'Plan ' . Str::random(4),
            'slug'            => 'plan-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $this->uniqueRefPrefix(),
            'plan'            => $plan,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);
    }

    private function makeUser(int $agencyId, string $role, bool $actif = true): User
    {
        return User::create([
            'agency_id'         => $agencyId,
            'nom'               => ucfirst($role),
            'prenom'            => 'Plan',
            'email'             => $role . '-' . Str::lower(Str::random(10)) . '@test.local',
            'password'          => Hash::make('password'),
            'role'              => $role,
            'actif'             => $actif,
            'email_verified_at' => now(),
        ]);
    }

    /** @return array<string,mixed> Payload valide pour POST /api/users. */
    private function newUserPayload(): array
    {
        return [
            'nom'      => 'Nouvel',
            'prenom'   => 'Agent',
            'email'    => 'new-' . Str::lower(Str::random(10)) . '@test.local',
            'role'     => User::ROLE_AGENT,
            'password' => 'password',
            'actif'    => true,
        ];
    }

    // ── 1. Quota d'utilisateurs (max_users) ──────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function standard_agency_blocks_user_creation_beyond_limit(): void
    {
        // Standard = 3 sièges actifs. On en occupe 3 (owner + 2 agents) → plein.
        $agency = $this->makeAgency(Agency::PLAN_STANDARD);
        $owner  = $this->makeUser($agency->id, User::ROLE_OWNER);
        for ($i = 0; $i < 2; $i++) {
            $this->makeUser($agency->id, User::ROLE_AGENT);
        }

        $this->actingAs($owner, 'sanctum');

        $this->postJson('/api/users', $this->newUserPayload())
            ->assertStatus(403)
            ->assertJsonFragment(['code' => 'user_limit_reached']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function standard_agency_allows_user_creation_under_limit(): void
    {
        // Standard = 3 sièges. Owner + 1 agent (2 actifs) → il reste une place.
        $agency = $this->makeAgency(Agency::PLAN_STANDARD);
        $owner  = $this->makeUser($agency->id, User::ROLE_OWNER);
        $this->makeUser($agency->id, User::ROLE_AGENT);

        $this->actingAs($owner, 'sanctum');

        $this->postJson('/api/users', $this->newUserPayload())
            ->assertStatus(201);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function deactivated_users_do_not_consume_a_seat(): void
    {
        // 2 agents actifs + 1 désactivé + owner = 3 ACTIFS sur 3.
        // Le compte désactivé ne compte pas → il reste 0 place : bloqué.
        $agency = $this->makeAgency(Agency::PLAN_STANDARD);
        $owner  = $this->makeUser($agency->id, User::ROLE_OWNER);
        for ($i = 0; $i < 2; $i++) {
            $this->makeUser($agency->id, User::ROLE_AGENT);
        }
        $this->makeUser($agency->id, User::ROLE_AGENT, actif: false);

        $this->actingAs($owner, 'sanctum');

        // 3 actifs = limite → bloqué malgré le 4e compte désactivé.
        $this->postJson('/api/users', $this->newUserPayload())
            ->assertStatus(403)
            ->assertJsonFragment(['code' => 'user_limit_reached']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function pro_agency_has_unlimited_users(): void
    {
        // Pro = max_users null (illimité). On dépasse les 3 de Standard.
        $agency = $this->makeAgency(Agency::PLAN_PRO);
        $owner  = $this->makeUser($agency->id, User::ROLE_OWNER);
        for ($i = 0; $i < 5; $i++) {
            $this->makeUser($agency->id, User::ROLE_AGENT);
        }

        $this->actingAs($owner, 'sanctum');

        $this->postJson('/api/users', $this->newUserPayload())
            ->assertStatus(201);
    }

    // ── 2. Modules premium (suppliers_expenses) ──────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function unknown_plan_cannot_access_premium_modules(): void
    {
        // Formule inconnue → repli le plus restrictif (« fail closed »).
        $agency = $this->makeAgency('formule-inconnue');
        $owner  = $this->makeUser($agency->id, User::ROLE_OWNER);

        $this->actingAs($owner, 'sanctum');

        $this->getJson('/api/fournisseurs')
            ->assertStatus(403)
            ->assertJsonFragment(['code' => 'feature_not_in_plan']);

        $this->getJson('/api/depenses')
            ->assertStatus(403)
            ->assertJsonFragment(['code' => 'feature_not_in_plan']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function standard_agency_can_access_premium_modules(): void
    {
        $agency = $this->makeAgency(Agency::PLAN_STANDARD);
        $owner  = $this->makeUser($agency->id, User::ROLE_OWNER);

        $this->actingAs($owner, 'sanctum');

        // Le module est inclus en Standard : la route n'est plus bloquée par le
        // gating de formule (200 = liste vide, pas un 403 feature_not_in_plan).
        $this->getJson('/api/fournisseurs')->assertStatus(200);
        $this->getJson('/api/depenses')->assertStatus(200);
    }

    // ── 3. Dossiers client et lien de suivi : Pro et plus ────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function standard_agency_has_no_client_files_nor_tracking_link(): void
    {
        $agency = $this->makeAgency(Agency::PLAN_STANDARD);
        $owner  = $this->makeUser($agency->id, User::ROLE_OWNER);

        $this->actingAs($owner, 'sanctum');

        foreach (['/api/dossiers', '/api/dossiers/suggestions', '/api/dossiers/reservation/1/suivi', '/api/dossiers/visa/1/suivi'] as $url) {
            $this->getJson($url)->assertStatus(403)->assertJsonFragment(['code' => 'feature_not_in_plan']);
        }
        $this->postJson('/api/dossiers', ['client_id' => 1])->assertStatus(403);
        $this->postJson('/api/dossiers/reservation/1/suivi/lien')->assertStatus(403);

        // L'agence voit dans /agency/me que ces modules lui manquent (le site masque les écrans).
        $modules = $this->getJson('/api/agency/me')->assertOk()->json('plan_limits.modules');
        $this->assertSame(3, $this->getJson('/api/agency/me')->json('plan_limits.max_users'));
        $this->assertContains('suppliers_expenses', $modules);
        $this->assertNotContains('dossiers', (array) $modules);
        $this->assertNotContains('suivi_client', (array) $modules);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function pro_and_trial_agencies_have_client_files_and_tracking_link(): void
    {
        foreach ([Agency::PLAN_PRO, Agency::PLAN_ENTERPRISE, Agency::PLAN_TRIAL] as $plan) {
            $agency = $this->makeAgency($plan);
            if ($plan === Agency::PLAN_TRIAL) {
                $agency->update(['status' => Agency::STATUS_TRIAL, 'trial_ends_at' => now()->addDays(10)]);
            }
            $owner = $this->makeUser($agency->id, User::ROLE_OWNER);
            $this->actingAs($owner, 'sanctum');

            $this->getJson('/api/dossiers')->assertStatus(200);
            $this->getJson('/api/dossiers/suggestions')->assertStatus(200);
            // Réservation inexistante : 404, la formule ne bloque plus.
            $this->getJson('/api/dossiers/reservation/999999999/suivi')->assertStatus(404);
        }
    }
}
