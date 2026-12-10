<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Contrôle d'accès aux routes de facturation (billing/*).
 *
 * L'état de l'abonnement et l'historique de paiement sont des données
 * sensibles : seuls owner/admin y accèdent (role:owner,admin). Un agent
 * doit recevoir un 403.
 *
 * Lance avec : php artisan test --filter=BillingAccessTest
 */
class BillingAccessTest extends TestCase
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

    private function uniqueRefPrefix(): string
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        return $prefix;
    }

    private function makeAgency(): Agency
    {
        return Agency::create([
            'name'            => 'BillingAg ' . Str::random(4),
            'slug'            => 'billing-ag-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $this->uniqueRefPrefix(),
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);
    }

    private function makeUser(int $agencyId, string $role): User
    {
        return User::create([
            'agency_id'         => $agencyId,
            'nom'               => 'U',
            'prenom'            => ucfirst($role),
            'email'             => $role . '-' . Str::lower(Str::random(10)) . '@test.local',
            'password'          => Hash::make('password'),
            'role'              => $role,
            'actif'             => true,
            'email_verified_at' => now(),
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function agent_cannot_read_billing_summary(): void
    {
        $agency = $this->makeAgency();
        $agent  = $this->makeUser($agency->id, User::ROLE_AGENT);

        $this->actingAs($agent, 'sanctum');
        $this->getJson('/api/billing/summary')->assertStatus(403);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function owner_can_read_billing_summary(): void
    {
        $agency = $this->makeAgency();
        $owner  = $this->makeUser($agency->id, User::ROLE_OWNER);

        $this->actingAs($owner, 'sanctum');
        $this->getJson('/api/billing/summary')->assertStatus(200)
            ->assertJsonStructure(['plan', 'status', 'prices']);
    }
}
