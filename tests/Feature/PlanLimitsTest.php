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
 *      de sièges ACTIFS. Basic = 1, Pro = 5, Premium = 10,
 *      Entreprise = illimité.
 *
 *   2. Modules premium (suppliers_expenses) — le middleware plan: bloque
 *      l'accès aux routes fournisseurs/dépenses avec
 *      403 { code: feature_not_in_plan } pour les formules qui n'incluent
 *      pas le module (formule inconnue : repli le plus restrictif), et laisse
 *      passer celles qui l'incluent (Basic, Pro, Premium, Entreprise).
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
            'password' => 'MotDePasse1',
            'actif'    => true,
        ];
    }

    // ── 1. Quota d'utilisateurs (max_users) ──────────────────────────────────

    /** Occupe $n sièges actifs (propriétaire compris) et se connecte comme propriétaire. */
    private function agenceAvec(string $plan, int $n): Agency
    {
        $agency = $this->makeAgency($plan);
        $owner  = $this->makeUser($agency->id, User::ROLE_OWNER);
        for ($i = 1; $i < $n; $i++) {
            $this->makeUser($agency->id, User::ROLE_AGENT);
        }
        Tenant::reset();
        $this->actingAs($owner, 'sanctum');

        return $agency;
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function each_plan_allows_its_number_of_users_and_no_more(): void
    {
        foreach ([[Agency::PLAN_STANDARD, 1, 'La formule Basic permet 1 utilisateur actif.'], [Agency::PLAN_PRO, 5, 'La formule Pro permet 5 utilisateurs actifs.'],
            [Agency::PLAN_PREMIUM, 10, 'La formule Premium permet 10 utilisateurs actifs.']] as [$plan, $limite, $message]) {
            // Une place libre : le dernier utilisateur passe, le suivant est refusé
            if ($limite > 1) {
                $this->agenceAvec($plan, $limite - 1);
                $this->postJson('/api/users', $this->newUserPayload())->assertStatus(201);
            } else {
                $this->agenceAvec($plan, $limite);
            }
            $r = $this->postJson('/api/users', $this->newUserPayload())->assertStatus(403)->assertJsonFragment(['code' => 'user_limit_reached', 'limit' => $limite]);
            $this->assertStringStartsWith($message, $r->json('message'));
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function deactivated_users_do_not_consume_a_seat(): void
    {
        $agency = $this->agenceAvec(Agency::PLAN_PRO, 4);
        $this->makeUser($agency->id, User::ROLE_AGENT, actif: false);

        // 4 actifs et 1 désactivé sur 5 : il reste une place, puis plus aucune
        $this->postJson('/api/users', $this->newUserPayload())->assertStatus(201);
        $this->postJson('/api/users', $this->newUserPayload())->assertStatus(403)->assertJsonFragment(['code' => 'user_limit_reached']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function enterprise_agency_has_unlimited_users(): void
    {
        $this->agenceAvec(Agency::PLAN_ENTERPRISE, 11);

        $this->postJson('/api/users', $this->newUserPayload())->assertStatus(201);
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

        // Le module est inclus en Basic : la route n'est plus bloquée par le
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
        $this->assertSame(1, $this->getJson('/api/agency/me')->json('plan_limits.max_users'));
        $this->assertContains('suppliers_expenses', $modules);
        $this->assertNotContains('dossiers', (array) $modules);
        $this->assertNotContains('suivi_client', (array) $modules);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function pro_and_trial_agencies_have_client_files_and_tracking_link(): void
    {
        foreach ([Agency::PLAN_PRO, Agency::PLAN_PREMIUM, Agency::PLAN_ENTERPRISE, Agency::PLAN_TRIAL] as $plan) {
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
