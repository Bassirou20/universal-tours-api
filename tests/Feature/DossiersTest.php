<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\DemandeVisa;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Dossiers clients, étape 1 : regrouper sans toucher à l'argent. */
class DossiersTest extends TestCase
{
    private Agency $a;
    private User $agent;
    private Client $fatou;
    private Client $moussa;
    private Reservation $billet;
    private Reservation $hotel;
    private Reservation $devis;
    private DemandeVisa $visa;
    private Reservation $autreClient;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        $this->a = $this->agence();
        $this->agent = $this->membre($this->a, User::ROLE_AGENT);

        Tenant::set($this->a->id, false);
        $this->fatou = Client::create(['agency_id' => $this->a->id, 'nom' => 'Sarr', 'prenom' => 'Fatou', 'telephone' => '770000001']);
        $this->moussa = Client::create(['agency_id' => $this->a->id, 'nom' => 'Ndiaye', 'prenom' => 'Moussa']);

        // Billet facturé et payé en partie
        $this->billet = $this->resa($this->fatou, 'billet_avion', Reservation::STATUT_CONFIRME, 375000);
        $this->billet->flightDetails()->create(['agency_id' => $this->a->id, 'ville_depart' => 'Dakar', 'ville_arrivee' => 'Paris', 'date_depart' => now()->addDays(20)->toDateString()]);
        $f = Facture::create(['agency_id' => $this->a->id, 'reservation_id' => $this->billet->id, 'numero' => 'F-' . Str::random(6), 'date_facture' => now()->toDateString(),
            'montant_sous_total' => 350000, 'montant_taxes' => 25000, 'montant_total' => 375000, 'statut' => 'emis']);
        $f->paiements()->create(['agency_id' => $this->a->id, 'montant' => 200000, 'mode_paiement' => 'especes', 'date_paiement' => now()->toDateString(), 'statut' => 'recu']);
        // Hôtel confirmé sans facture (à trier)
        $this->hotel = $this->resa($this->fatou, 'hotel', Reservation::STATUT_CONFIRME, 120000);
        $this->hotel->hotelDetails()->create(['agency_id' => $this->a->id, 'etablissement' => 'Terrou-Bi', 'date_arrivee' => now()->addDays(21)->toDateString(), 'date_depart' => now()->addDays(25)->toDateString()]);
        // Devis : facture en brouillon, rien de dû
        $this->devis = $this->resa($this->fatou, 'hotel', Reservation::STATUT_EN_ATTENTE, 80000);
        Facture::create(['agency_id' => $this->a->id, 'reservation_id' => $this->devis->id, 'numero' => 'D-' . Str::random(6), 'date_facture' => now()->toDateString(),
            'montant_sous_total' => 80000, 'montant_taxes' => 0, 'montant_total' => 80000, 'statut' => 'brouillon']);
        // Visa facturé, non payé
        $this->visa = DemandeVisa::create(['agency_id' => $this->a->id, 'client_id' => $this->fatou->id, 'reference' => 'VIS-' . Str::random(5), 'pays_destination' => 'France',
            'statut' => DemandeVisa::STATUT_CONSTITUTION, 'montant_total' => 90000, 'date_voyage' => now()->addDays(20)->toDateString()]);
        Facture::create(['agency_id' => $this->a->id, 'demande_visa_id' => $this->visa->id, 'numero' => 'V-' . Str::random(6), 'date_facture' => now()->toDateString(),
            'montant_sous_total' => 90000, 'montant_taxes' => 0, 'montant_total' => 90000, 'statut' => 'emis']);
        // Un achat d'un autre client
        $this->autreClient = $this->resa($this->moussa, 'hotel', Reservation::STATUT_CONFIRME, 50000);
        Tenant::reset();
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(): Agency
    {
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());

        return Agency::create(['name' => 'Dossiers ' . $p, 'slug' => 'dos-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'plan' => Agency::PLAN_PRO,
            'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
    }

    private function membre(Agency $a, string $role): User
    {
        return User::create(['agency_id' => $a->id, 'nom' => 'N', 'prenom' => $role, 'role' => $role, 'actif' => true,
            'email' => 'dos-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
    }

    private function resa(Client $c, string $type, string $statut, float $total): Reservation
    {
        return Reservation::create(['agency_id' => $this->a->id, 'client_id' => $c->id, 'type' => $type, 'statut' => $statut,
            'reference' => strtoupper(Str::random(8)), 'montant_total' => $total]);
    }

    /** L'argent ne bouge jamais : mêmes factures, mêmes paiements, mêmes montants. */
    private function argent(): string
    {
        $f = Facture::withoutGlobalScopes()->where('agency_id', $this->a->id)->orderBy('id')->get(['id', 'statut', 'montant_total', 'reservation_id', 'demande_visa_id'])->toJson();
        $p = Paiement::withoutGlobalScopes()->where('agency_id', $this->a->id)->orderBy('id')->get(['id', 'facture_id', 'montant', 'statut'])->toJson();

        return md5($f . $p);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_dossier_groups_a_clients_purchases_and_adds_up_their_invoices(): void
    {
        $avant = $this->argent();
        $this->actingAs($this->agent, 'sanctum');

        $d = $this->postJson('/api/dossiers', ['client_id' => $this->fatou->id, 'elements' => [
            ['type' => 'reservation', 'id' => $this->billet->id], ['type' => 'reservation', 'id' => $this->hotel->id],
            ['type' => 'reservation', 'id' => $this->devis->id], ['type' => 'visa', 'id' => $this->visa->id],
        ]])->assertCreated()->json();

        $this->assertMatchesRegularExpression('/^' . $this->a->ref_prefix . '-DOS-\d{6}-001$/', $d['reference']);
        $this->assertEqualsCanonicalizing(['Dakar - Paris', 'Visa France', 'Terrou-Bi'], explode(', ', $d['titre']), 'Titre proposé à partir des éléments.');
        $this->assertCount(4, $d['elements']);
        $t = $d['totaux'];
        $this->assertEquals(465000, $t['facture'], 'Billet et visa facturés ; le devis (brouillon) et l\'hôtel sans facture ne comptent pas.');
        $this->assertEquals(200000, $t['paye']);
        $this->assertEquals(265000, $t['reste']);
        $this->assertSame(1, $t['sans_facture']['nombre']);
        $this->assertEquals(120000, $t['sans_facture']['montant']);
        $this->assertSame(1, $t['devis']['nombre']);
        $this->assertSame(now()->addDays(20)->toDateString(), $t['premier_depart']);

        // La fiche de la réservation montre son dossier
        $this->getJson("/api/reservations/{$this->billet->id}")->assertOk()->assertJsonPath('dossier.reference', $d['reference']);
        $this->getJson("/api/demandes-visa/{$this->visa->id}")->assertOk()->assertJsonPath('dossier.id', $d['id']);

        // Retirer un élément, puis supprimer le dossier : les éléments restent, l'argent n'a pas bougé
        $this->deleteJson("/api/dossiers/{$d['id']}/elements/reservation/{$this->devis->id}")->assertOk()->assertJsonCount(3, 'elements');
        $this->deleteJson("/api/dossiers/{$d['id']}")->assertNoContent();
        $this->assertNull($this->billet->fresh()->dossier_id);
        $this->assertNull(DemandeVisa::withoutGlobalScopes()->find($this->visa->id)->dossier_id);
        $this->assertSame($avant, $this->argent(), 'Aucune facture ni aucun paiement ne change.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_dossier_only_takes_its_own_clients_purchases_within_the_agency(): void
    {
        $this->actingAs($this->agent, 'sanctum');
        $d = $this->postJson('/api/dossiers', ['client_id' => $this->fatou->id, 'titre' => 'Paris en famille'])->assertCreated()->json();
        $this->assertSame('Paris en famille', $d['titre']);

        $this->postJson("/api/dossiers/{$d['id']}/elements", ['elements' => [['type' => 'reservation', 'id' => $this->autreClient->id]]])
            ->assertStatus(422)->assertJsonValidationErrors('elements');
        $this->postJson("/api/dossiers/{$d['id']}/elements", ['elements' => [['type' => 'facture', 'id' => 1]]])->assertStatus(422);

        // Candidats : les achats de Fatou, pas ceux de Moussa
        $ids = collect($this->getJson("/api/dossiers/{$d['id']}/a-ajouter")->assertOk()->json('data'))->map(fn ($e) => $e['type'] . $e['id'])->all();
        $this->assertContains('reservation' . $this->billet->id, $ids);
        $this->assertContains('visa' . $this->visa->id, $ids);
        $this->assertNotContains('reservation' . $this->autreClient->id, $ids);

        // Une autre agence ne voit ni le dossier, ni les achats de celle-ci
        $autre = $this->membre($this->agence(), User::ROLE_OWNER);
        $this->actingAs($autre, 'sanctum');
        $this->getJson("/api/dossiers/{$d['id']}")->assertNotFound();
        $this->assertSame(0, $this->getJson('/api/dossiers')->assertOk()->json('total'));
        $this->postJson('/api/dossiers', ['client_id' => $this->fatou->id])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function purchases_made_the_same_day_are_proposed_for_grouping_and_can_be_dismissed(): void
    {
        $this->actingAs($this->agent, 'sanctum');
        $s = $this->getJson('/api/dossiers/suggestions')->assertOk()->json();
        $this->assertSame(1, $s['total'], "Fatou : 4 achats le même jour. Moussa n'en a qu'un.");
        $g = $s['groupes'][0];
        $this->assertSame($this->fatou->id, $g['client']['id']);
        $this->assertCount(4, $g['elements']);
        $this->assertSame(1, $this->getJson('/api/dossiers')->assertOk()->json('suggestions'));

        // Écarter : la proposition ne revient pas
        $this->postJson('/api/dossiers/suggestions/ignorer', ['cle' => $g['cle']])->assertNoContent();
        $this->assertSame(0, $this->getJson('/api/dossiers/suggestions')->json('total'));

        // Un regroupement accepté fait aussi disparaître la proposition
        Agency::whereKey($this->a->id)->update(['regroupements_ignores' => null]);
        $this->postJson('/api/dossiers', ['client_id' => $this->fatou->id, 'elements' => array_map(fn ($e) => ['type' => $e['type'], 'id' => $e['id']], $g['elements'])])->assertCreated();
        $this->assertSame(0, $this->getJson('/api/dossiers/suggestions')->json('total'));
        $this->assertSame(1, $this->getJson('/api/dossiers?search=Sarr')->json('total'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function merging_client_records_moves_their_dossiers(): void
    {
        Tenant::set($this->a->id, false);
        $d = Dossier::create(['agency_id' => $this->a->id, 'client_id' => $this->moussa->id, 'reference' => 'T-DOS-' . Str::random(6)]);
        \App\Services\ClientFusion::fusionner($this->fatou, $this->moussa);
        Tenant::reset();

        $this->assertSame($this->fatou->id, (int) Dossier::withoutGlobalScopes()->find($d->id)->client_id);
    }
}
