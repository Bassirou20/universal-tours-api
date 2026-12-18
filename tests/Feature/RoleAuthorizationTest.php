<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Tests de contrôle d'accès par rôle (RoleMiddleware) au niveau HTTP.
 *
 * Vérifie que les barrières `role:...` tiennent réellement sur l'API :
 *   - un agent ne peut PAS atteindre les routes admin (users, logs) ; les fournisseurs lui sont ouverts
 *   - un owner/admin ne peut PAS atteindre les routes super-admin
 *   - un non-authentifié est rejeté (401)
 *   - un super_admin accède bien à son périmètre
 *
 * Couvre la crainte n°1 d'un SaaS multi-tenant : escalade de privilèges
 * (un employé qui liste/modifie les comptes, ou pilote la plateforme).
 *
 * Convention : DB live (pas de RefreshDatabase). Données jetables nettoyées
 * dans tearDown.
 *
 * Lance avec : php artisan test --filter=RoleAuthorizationTest
 */
class RoleAuthorizationTest extends TestCase
{
    private Agency $agency;
    private User $owner;
    private User $admin;
    private User $agent;
    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();

        $this->agency     = $this->makeActiveAgency();
        $this->owner      = $this->makeUser($this->agency->id, User::ROLE_OWNER);
        $this->admin      = $this->makeUser($this->agency->id, User::ROLE_ADMIN);
        $this->agent      = $this->makeUser($this->agency->id, User::ROLE_AGENT);
        $this->superAdmin = $this->makeUser(null, User::ROLE_SUPER_ADMIN);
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

    private function makeActiveAgency(): Agency
    {
        $suffix = strtoupper(Str::random(3));
        $agency = Agency::create([
            'name'            => 'RoleTest ' . $suffix,
            'slug'            => 'role-test-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $this->uniqueRefPrefix(),
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);

        return $agency;
    }

    /** Génère un ref_prefix (3 car. max, unique) sans collision avec l'existant. */
    private function uniqueRefPrefix(): string
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        return $prefix;
    }

    private function makeUser(?int $agencyId, string $role): User
    {
        $user = User::create([
            'agency_id' => $agencyId,
            'nom'       => 'Test',
            'prenom'    => ucfirst($role),
            'email'     => $role . '-' . Str::lower(Str::random(10)) . '@test.local',
            'password'  => Hash::make('password'),
            'role'      => $role,
            'actif'     => true,
        ]);

        return $user;
    }

    // ── Agent : aucun accès admin ────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function agent_cannot_list_users(): void
    {
        $this->auth($this->agent);
        $this->getJson('/api/users')->assertStatus(403);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function agent_has_full_access_to_fournisseurs(): void
    {
        $this->auth($this->agent);
        $this->getJson('/api/fournisseurs')->assertOk();
        $id = $this->postJson('/api/fournisseurs', ['nom' => 'Agent ' . Str::random(6), 'type' => 'billets'])->assertSuccessful()->json('fournisseur.id');
        $this->getJson("/api/fournisseurs/{$id}")->assertOk();
        $this->putJson("/api/fournisseurs/{$id}", ['nom' => 'Agent modifié ' . Str::random(6), 'type' => 'hotels'])->assertOk()->assertJsonPath('fournisseur.type', 'hotels');
        $this->deleteJson("/api/fournisseurs/{$id}")->assertSuccessful();
        $this->getJson("/api/fournisseurs/{$id}")->assertNotFound();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function agent_cannot_access_activity_logs(): void
    {
        $this->auth($this->agent);
        $this->getJson('/api/activity-logs')->assertStatus(403);
    }

    // ── Owner/Admin : accès admin OK, mais pas super-admin ───────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function owner_can_list_users(): void
    {
        $this->auth($this->owner);
        $this->getJson('/api/users')->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_can_list_users(): void
    {
        $this->auth($this->admin);
        $this->getJson('/api/users')->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function owner_cannot_access_super_admin_stats(): void
    {
        $this->auth($this->owner);
        $this->getJson('/api/super-admin/stats')->assertStatus(403);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function admin_cannot_access_super_admin_stats(): void
    {
        $this->auth($this->admin);
        $this->getJson('/api/super-admin/stats')->assertStatus(403);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function owner_cannot_broadcast_announcement(): void
    {
        $this->auth($this->owner);
        $this->postJson('/api/super-admin/announcements', [
            'title' => 'X', 'body' => 'Y',
        ])->assertStatus(403);
    }

    // ── Super-admin : accès à son périmètre ──────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function super_admin_can_access_super_admin_stats(): void
    {
        $this->auth($this->superAdmin);
        $this->getJson('/api/super-admin/stats')->assertStatus(200);
    }

    // ── Non authentifié : rejeté ─────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/users')->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function unauthenticated_cannot_reach_super_admin(): void
    {
        $this->getJson('/api/super-admin/stats')->assertStatus(401);
    }
}
