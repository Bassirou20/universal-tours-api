<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Recherche globale (palette Ctrl+K). */
class GlobalSearchTest extends TestCase
{
    private function makeAgencyWithOwner(): array
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        $agency = Agency::create([
            'name' => 'Recherche ' . Str::random(4), 'slug' => 'recherche-' . Str::lower(Str::random(8)),
            'ref_prefix' => $prefix, 'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);
        $owner = User::create([
            'agency_id' => $agency->id, 'nom' => 'Owner', 'prenom' => 'Search',
            'email' => 'owner-' . Str::lower(Str::random(10)) . '@test.local',
            'password' => Hash::make('password'), 'role' => User::ROLE_OWNER, 'actif' => true,
        ]);
        return [$agency, $owner];
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function finds_clients_reservations_and_cotations_of_the_agency_only(): void
    {
        [$agency, $owner] = $this->makeAgencyWithOwner();
        [$other] = $this->makeAgencyWithOwner();
        $token = 'Zq' . Str::lower(Str::random(6));

        Tenant::set($agency->id, false);
        $client = Client::create(['nom' => "Diop{$token}", 'prenom' => 'Fatou', 'telephone' => '+221770000000']);
        Tenant::set($other->id, false);
        Client::create(['nom' => "Diop{$token}", 'prenom' => 'Intrus']);
        Tenant::reset();

        $this->actingAs($owner, 'sanctum');

        $this->postJson('/api/reservations', [
            'type' => 'hotel', 'client_id' => $client->id, 'nombre_personnes' => 1, 'montant_total' => 100000,
            'hotel_details' => ['etablissement' => 'Hôtel Test', 'date_arrivee' => '2027-01-10', 'date_depart' => '2027-01-11'],
        ])->assertCreated();
        $this->postJson('/api/cotations', [
            'titre' => "Circuit {$token}", 'pax_payants' => 10, 'lignes' => [],
        ])->assertCreated();

        $res = $this->getJson('/api/search?q=' . urlencode($token))->assertOk();
        $res->assertJsonCount(1, 'clients')
            ->assertJsonPath('clients.0.nom', "Fatou Diop{$token}")
            ->assertJsonCount(1, 'reservations')
            ->assertJsonPath('reservations.0.client', "Fatou Diop{$token}")
            ->assertJsonCount(1, 'factures')
            ->assertJsonCount(1, 'cotations')
            ->assertJsonPath('cotations.0.titre', "Circuit {$token}");

        // Recherche « prénom nom »
        $this->getJson('/api/search?q=' . urlencode("Fatou Diop{$token}"))->assertJsonCount(1, 'clients');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function short_queries_return_nothing(): void
    {
        [, $owner] = $this->makeAgencyWithOwner();
        $this->actingAs($owner, 'sanctum');
        $this->getJson('/api/search?q=a')->assertOk()->assertExactJson([
            'clients' => [], 'reservations' => [], 'visas' => [], 'factures' => [], 'cotations' => [], 'voyages' => [], 'inscriptions' => [],
        ]);
    }
}
