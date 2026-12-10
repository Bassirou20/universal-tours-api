<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\ClientAvoir;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Utiliser un avoir sur une facture la paie vraiment : le solde et la facture baissent ensemble. */
class AvoirUtilisationTest extends TestCase
{
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $a = Agency::create(['name' => 'Av', 'slug' => 'av-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $u = User::create(['agency_id' => $a->id, 'nom' => 'O', 'prenom' => 'T', 'role' => User::ROLE_OWNER, 'actif' => true, 'email' => 'av-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        Tenant::set($a->id, false);
        $this->client = Client::create(['agency_id' => $a->id, 'nom' => 'Ba', 'prenom' => 'Moussa']);
        Tenant::reset();
        $this->actingAs($u, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function using_credit_on_an_invoice_records_a_payment(): void
    {
        $this->postJson('/api/avoirs', ['client_id' => $this->client->id, 'type' => 'depot', 'montant' => 100000])->assertCreated();
        $r = $this->postJson('/api/reservations', [
            'type' => 'billet_avion', 'client_id' => $this->client->id, 'passenger_is_client' => true, 'nombre_personnes' => 1,
            'montant_sous_total' => 70000, 'montant_taxes' => 10000, 'montant_total' => 80000,
        ])->assertCreated()->json();
        $f = Facture::withoutGlobalScopes()->where('reservation_id', $r['id'])->firstOrFail();

        $this->postJson('/api/avoirs', ['client_id' => $this->client->id, 'type' => 'utilisation', 'montant' => 30000, 'facture_id' => $f->id])
            ->assertCreated()->assertJsonPath('solde_apres', 70000);

        $p = Paiement::withoutGlobalScopes()->where('facture_id', $f->id)->sole();
        $this->assertSame(Paiement::MODE_AVOIR, $p->mode_paiement);
        $this->assertEquals(30000, (float) $p->montant);
        $this->assertSame(1, ClientAvoir::withoutGlobalScopes()->where('client_id', $this->client->id)->where('type', 'utilisation')->count(), 'Une seule sortie du solde.');
        $this->getJson("/api/clients/{$this->client->id}/solde-avoir")->assertJsonPath('solde', 70000);

        // Plus que le reste de la facture : refusé, rien ne bouge
        $this->postJson('/api/avoirs', ['client_id' => $this->client->id, 'type' => 'utilisation', 'montant' => 60000, 'facture_id' => $f->id])->assertStatus(422);
        $this->getJson("/api/clients/{$this->client->id}/solde-avoir")->assertJsonPath('solde', 70000);
    }
}
