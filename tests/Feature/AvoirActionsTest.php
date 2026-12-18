<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\ClientAvoir;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\User;
use App\Support\RecuPdf;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Actions sur les mouvements d'avoir : détail, correction, remboursement,
 * reçu PDF et annulation.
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
        $this->assertTrue($show['annulable']);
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

        Tenant::set($this->agencyId, false);
        $depot = RecuPdf::donneesAvoir(ClientAvoir::findOrFail($d['id']));
        $this->assertSame(['AVIS DE RECETTE', ['Reçu de', 'Fatou Sarr'], false], [$depot['titre'], $depot['client'], $depot['a_signer']]);
        Tenant::reset();
        $r = $this->postJson('/api/avoirs', ['client_id' => $this->client->id, 'type' => 'utilisation', 'montant' => 40000, 'remboursement' => true, 'mode_remboursement' => 'wave', 'notes' => 'Voyage annulé'])->json('avoir');
        Tenant::set($this->agencyId, false);
        $rendu = RecuPdf::donneesAvoir(ClientAvoir::findOrFail($r['id']));
        $this->assertSame(['AVIS DE REMBOURSEMENT', ['Rendu à', 'Fatou Sarr'], true], [$rendu['titre'], $rendu['client'], $rendu['a_signer']]);
        $this->assertSame(['Motif', 'Avoir rendu au client, Voyage annulé'], $rendu['objet']);
        $this->assertSame([['mode' => 'Wave', 'montant' => 40000.0, 'reference' => null]], $rendu['modes']);
        $this->assertSame([40000.0, 60000.0, 60000.0], array_column($rendu['colonnes'], 2));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function cancelling_an_avoir_payment_gives_the_credit_back_and_reopens_the_invoice(): void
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
        $this->assertTrue($this->getJson("/api/avoirs/{$util->id}")->json('annulable'));
        $this->deleteJson("/api/avoirs/{$util->id}")->assertStatus(422);
        $this->assertNull($util->fresh()?->annule_le);

        // Annulée depuis les avoirs : le paiement l'est aussi, la facture redevient due, l'avoir revient
        $this->postJson("/api/avoirs/{$util->id}/annuler", ['motif' => 'Mauvais client'])->assertOk()->assertJsonPath('solde_actuel', 100000);
        $p = Paiement::withoutGlobalScopes()->find($util->paiement_id);
        $this->assertSame(['annule', 'Mauvais client'], [$p->statut, $p->motif_annulation]);
        $this->assertSame('emis', Facture::withoutGlobalScopes()->find($p->facture_id)->statut);
        $show = $this->getJson("/api/avoirs/{$util->id}")->assertOk()->json();
        $this->assertSame('Mauvais client', $show['avoir']['motif_annulation']);
        $this->assertSame('Test Owner', $show['annule_par']);
        $this->assertFalse($show['annulable']);
        $this->postJson("/api/avoirs/{$util->id}/annuler", ['motif' => 'Encore'])->assertStatus(422)->assertJsonPath('message', 'Ce mouvement est déjà annulé.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_cancelled_movement_stays_visible_and_no_longer_counts(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $a = $this->depot(100000);
        $b = $this->depot(50000);
        $this->postJson("/api/avoirs/{$a['id']}/annuler", [])->assertStatus(422)->assertJsonValidationErrors('motif');

        $this->actingAs($this->agent, 'sanctum');
        $this->postJson("/api/avoirs/{$a['id']}/annuler", ['motif' => 'Doublon'])->assertForbidden();
        $this->actingAs($this->owner, 'sanctum');
        $this->postJson("/api/avoirs/{$a['id']}/annuler", ['motif' => 'Doublon'])->assertOk()->assertJsonPath('solde_actuel', 50000);

        // Toujours dans la liste, dans son onglet, mais plus dans les totaux ni le solde suivant
        $liste = collect($this->getJson('/api/avoirs')->assertOk()->json('data'));
        $this->assertCount(2, $liste);
        $this->assertNotNull($liste->firstWhere('id', $a['id'])['annule_le']);
        $this->assertEquals(50000, $liste->firstWhere('id', $b['id'])['solde_apres']);
        $this->assertSame([$a['id']], collect($this->getJson('/api/avoirs?type=annule')->json('data'))->pluck('id')->all());
        $this->assertSame([$b['id']], collect($this->getJson('/api/avoirs?type=depot')->json('data'))->pluck('id')->all());
        $this->assertEquals(50000, $this->getJson('/api/avoirs/stats')->json('solde_global'));
        $this->assertEquals(50000, $this->getJson("/api/clients/{$this->client->id}/solde-avoir")->json('solde'));
        $this->patchJson("/api/avoirs/{$a['id']}", ['notes' => 'x'])->assertStatus(422);
        $this->getJson("/api/avoirs/{$a['id']}/recu")->assertStatus(422);

        // Argent déjà rendu : le dépôt ne s'annule qu'après le remboursement
        $r = $this->postJson('/api/avoirs', ['client_id' => $this->client->id, 'type' => 'utilisation', 'montant' => 50000, 'remboursement' => true, 'mode_remboursement' => 'especes'])->assertCreated()->json('avoir');
        $this->postJson("/api/avoirs/{$b['id']}/annuler", ['motif' => 'Erreur'])->assertStatus(422);
        $this->postJson("/api/avoirs/{$r['id']}/annuler", ['motif' => 'Le client a changé d’avis'])->assertOk()->assertJsonPath('solde_actuel', 50000);
        $this->postJson("/api/avoirs/{$b['id']}/annuler", ['motif' => 'Erreur'])->assertOk()->assertJsonPath('solde_actuel', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function credit_born_from_a_cancelled_sale_is_refunded_not_cancelled(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        Tenant::set($this->agencyId, false);
        $f = Facture::create(['agency_id' => $this->agencyId, 'numero' => 'F-' . Str::random(6), 'date_facture' => now(), 'montant_total' => 1000, 'montant_sous_total' => 1000, 'statut' => 'emis']);
        $p = $f->paiements()->create(['montant' => -1000, 'mode_paiement' => 'avoir', 'statut' => 'recu', 'date_paiement' => now()]);
        $a = ClientAvoir::create(['client_id' => $this->client->id, 'type' => 'depot', 'montant' => 1000, 'solde_apres' => 1000, 'reference' => 'AV-ANN-1', 'paiement_id' => $p->id, 'date_avoir' => now()]);
        Tenant::reset();
        $this->assertFalse($this->getJson("/api/avoirs/{$a->id}")->json('annulable'));
        $this->assertStringContainsString('Rendre au client', $this->postJson("/api/avoirs/{$a->id}/annuler", ['motif' => 'x'])->assertStatus(422)->json('message'));
    }
}
