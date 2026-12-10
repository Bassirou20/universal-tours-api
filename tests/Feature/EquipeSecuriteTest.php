<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Gestion de l'équipe : le compte du propriétaire ne peut pas être pris par un admin. */
class EquipeSecuriteTest extends TestCase
{
    private User $owner;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $a = Agency::create(['name' => 'Eq', 'slug' => 'eq-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'plan' => Agency::PLAN_ENTERPRISE ?? Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $mk = fn (string $role) => User::create(['agency_id' => $a->id, 'nom' => ucfirst($role), 'prenom' => 'T', 'role' => $role, 'actif' => true, 'email' => $role . '-' . Str::lower(Str::random(8)) . '@test.local', 'password' => Hash::make('MotDePasse1')]);
        $this->owner = $mk(User::ROLE_OWNER);
        $this->admin = $mk(User::ROLE_ADMIN);
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function an_admin_cannot_take_over_the_owner_account(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $this->postJson("/api/users/{$this->owner->id}/reset-password")->assertStatus(403);
        $this->putJson("/api/users/{$this->owner->id}", ['role' => 'agent'])->assertStatus(403);
        $this->deleteJson("/api/users/{$this->owner->id}")->assertStatus(422);
        $this->postJson('/api/users/bulk', ['action' => 'deactivate', 'ids' => [$this->owner->id]])->assertOk()->assertJsonPath('updated', 0);
        $o = $this->owner->fresh();
        $this->assertSame(User::ROLE_OWNER, $o->role);
        $this->assertTrue((bool) $o->actif);

        // Et personne ne change son propre rôle
        $this->putJson("/api/users/{$this->admin->id}", ['role' => 'agent', 'nom' => 'Admin'])->assertOk();
        $this->assertSame(User::ROLE_ADMIN, $this->admin->fresh()->role);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_new_member_without_password_gets_a_temporary_one(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $r = $this->postJson('/api/users', ['nom' => 'Ndiaye', 'prenom' => 'Awa', 'email' => 'awa-' . Str::lower(Str::random(8)) . '@test.local', 'role' => 'agent'])->assertCreated();
        $temp = $r->json('temp_password');
        $this->assertNotEmpty($temp);
        $u = User::findOrFail($r->json('id'));
        $this->assertTrue((bool) $u->must_change_password);
        $this->assertTrue(Hash::check($temp, $u->password));
        // Le propriétaire, lui, peut gérer l'admin
        $this->postJson("/api/users/{$this->admin->id}/reset-password")->assertOk();
    }
}
