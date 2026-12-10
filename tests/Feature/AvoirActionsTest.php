<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\ClientAvoir;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Actions sur les mouvements d'avoir : détail, correction, remboursement,
 * reçu PDF et suppression protégée.
 */
class AvoirActionsTest extends TestCase
{
    private User $owner;
    private User $agent;
    private Client $client;
    private int $agencyId;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $agency = Agency::create([
            'name' => 'Avoir ' . Str::random(4), 'slug' => 'avoir-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $this->agencyId = $agency->id;
        $mk = fn (string $role) => User::create([
            'agency_id' => $agency->id, 'nom' => ucfirst($role), 'prenom' => 'Test', 'role' => $role, 'actif' => true,
            'email' => $role . '-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
        $this->owner = $mk(User::ROLE_OWNER);
        $this->agent = $mk(User::ROLE_AGENT);
        Tenant::set($agency->id, false);
        $this->client = Client::create(['agency_id' => $agency->id, 'nom' => 'Sarr', 'prenom' => 'Fatou', 'telephone' => '770000001']);
        Tenant::reset();
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function depot(float $montant = 100000): array
    {
        return $this->postJson('/api/avoirs', ['client_id' => $this->client->id, 'type' => 'depot', 'montant' => $montant])
            ->assertStatus(201)->json('avoir');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function detail_and_correction(): void
    {
        $this->actingAs($this->agent, 'sanctum');
        $d = $this->depot();

        $show = $this->getJson("/api/avoirs/{$d['id']}")->assertOk()->json();
        $this->assertEquals(100000, $show['solde_actuel']);
        $this->assertFalse($show['remboursement']);
        $this->assertTrue($show['supprimable']);
        $this->assertSame('Fatou', $show['avoir']['client']['prenom']);

        // Un agent ne corrige pas un mouvement ; un administrateur oui (sans toucher au montant)
        $this->patchJson("/api/avoirs/{$d['id']}", ['notes' => 'Dépôt espèces'])->assertForbidden();
        $this->actingAs($this->owner, 'sanctum');
        $res = $this->patchJson("/api/avoirs/{$d['id']}", ['notes' => 'Dépôt espèces', 'reference' => 'REC-0042', 'montant' => 1])->assertOk()->json();
        $this->assertSame('REC-0042', $res['reference']);
        $this->assertSame('Dépôt espèces', $res['notes']);
        $this->assertEquals(100000, $res['montant'], 'Le montant ne se modifie pas.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refund_decreases_the_balance_and_cannot_exceed_it(): void
    {
        $this->actingAs($this->agent, 'sanctum');
        $this->depot(100000);

        $this->postJson('/api/avoirs', [
            'client_id' => $this->client->id, 'type' => 'utilisation', 'montant' => 150000, 'remboursement' => true,
        ])->assertStatus(422);

        $r = $this->postJson('/api/avoirs', [
            'client_id' => $this->client->id, 'type' => 'depot', 'montant' => 40000,
            'remboursement' => true, 'mode_remboursement' => 'wave', 'notes' => 'Voyage annulé',
        ])->assertStatus(201)->json('avoir');

        $this->assertSame('utilisation', $r['type'], 'Un remboursement est toujours une sortie.');
        $this->assertStringStartsWith('AV-RMB-', $r['reference']);
        $this->assertSame('Remboursement au client (Wave). Voyage annulé', $r['notes']);
        $this->assertEquals(60000, $this->getJson("/api/clients/{$this->client->id}/solde-avoir")->json('solde'));
        $this->assertTrue($this->getJson("/api/avoirs/{$r['id']}")->json('remboursement'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function receipt_pdf_is_generated(): void
    {
        $this->actingAs($this->agent, 'sanctum');
        $d = $this->depot();
        $res = $this->get("/api/avoirs/{$d['id']}/recu");
        $res->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $res->headers->get('content-type'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function an_avoir_payment_line_cannot_be_deleted_directly(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $this->depot(100000);

        // Paiement d'une facture (demande de visa) par avoir : crée une utilisation liée au paiement
        $d = $this->postJson('/api/demandes-visa', [
            'client_id' => $this->client->id, 'pays_destination' => 'France', 'frais_consulaires' => 20000, 'frais_service' => 10000,
            'demandeurs' => [['prenom' => 'Fatou', 'nom' => 'Sarr']],
        ])->assertStatus(201)->json();
        $this->postJson("/api/demandes-visa/{$d['id']}/encaisser", ['montant' => 30000, 'mode_paiement' => 'avoir'])->assertStatus(201);

        $util = ClientAvoir::withoutGlobalScopes()->where('client_id', $this->client->id)->whereNotNull('paiement_id')->first();
        $this->assertNotNull($util);
        $this->assertFalse($this->getJson("/api/avoirs/{$util->id}")->json('supprimable'));
        $this->deleteJson("/api/avoirs/{$util->id}")->assertStatus(422);
        $this->assertNotNull(ClientAvoir::withoutGlobalScopes()->find($util->id));
    }
}
