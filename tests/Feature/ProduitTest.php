<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Produit;
use App\Models\Reservation;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Catalogue des services : nombre d'utilisations, désactivation, et
 * suppression refusée pour un service déjà utilisé (l'historique garde son nom).
 */
class ProduitTest extends TestCase
{
    private User $owner;
    private int $agencyId;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $agency = Agency::create([
            'name' => 'Prod ' . Str::random(4), 'slug' => 'prod-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $this->agencyId = $agency->id;
        $this->owner = User::create([
            'agency_id' => $agency->id, 'nom' => 'Owner', 'prenom' => 'Prod', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'prod-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function client(): int
    {
        return Client::create(['agency_id' => $this->agencyId, 'nom' => 'Client ' . Str::random(4)])->id;
    }

    private function produit(array $o = []): array
    {
        return $this->postJson('/api/produits', array_merge(
            ['type' => 'hotel', 'nom' => 'Hôtel ' . Str::random(4), 'prix_base' => 45000], $o
        ))->assertStatus(201)->json('produit');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function list_includes_usage_and_filters_on_active(): void
    {
        $utilise = $this->produit();
        $libre = $this->produit(['actif' => false]);

        Tenant::set($this->agencyId, false);
        Reservation::create(['agency_id' => $this->agencyId, 'client_id' => $this->client(), 'type' => Reservation::TYPE_HOTEL, 'produit_id' => $utilise['id'],
            'reference' => 'P-' . Str::random(6), 'statut' => Reservation::STATUT_CONFIRME, 'montant_total' => 45000]);
        Tenant::reset();

        $rows = collect($this->getJson('/api/produits?per_page=100')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(1, $rows[$utilise['id']]['utilisations']);
        $this->assertSame(0, $rows[$libre['id']]['utilisations']);

        $actifs = collect($this->getJson('/api/produits?actif=1&per_page=100')->json('data'))->pluck('id');
        $this->assertTrue($actifs->contains($utilise['id']));
        $this->assertFalse($actifs->contains($libre['id']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_used_service_cannot_be_deleted_but_can_be_deactivated(): void
    {
        $p = $this->produit();
        Tenant::set($this->agencyId, false);
        $r = Reservation::create(['agency_id' => $this->agencyId, 'client_id' => $this->client(), 'type' => Reservation::TYPE_HOTEL, 'produit_id' => $p['id'],
            'reference' => 'P-' . Str::random(6), 'statut' => Reservation::STATUT_CONFIRME, 'montant_total' => 45000]);
        Tenant::reset();

        $this->deleteJson("/api/produits/{$p['id']}")->assertStatus(422)->assertJson(['code' => 'produit_utilise']);
        $this->assertSame($p['id'], (int) Reservation::withoutGlobalScopes()->find($r->id)->produit_id, "L'historique garde le service.");

        // Désactivation avec un booléen JSON
        $this->patchJson("/api/produits/{$p['id']}", ['actif' => false])->assertOk()->assertJson(['actif' => false]);
        // Modifier le prix ne le réactive pas
        $this->putJson("/api/produits/{$p['id']}", ['prix_base' => 50000])->assertOk()->assertJson(['actif' => false]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function an_unused_service_can_be_deleted(): void
    {
        $p = $this->produit();
        $this->deleteJson("/api/produits/{$p['id']}")->assertNoContent();
        $this->assertNull(Produit::withoutGlobalScopes()->find($p['id']));
    }
}
