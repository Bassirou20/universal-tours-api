<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Depense;
use App\Models\Fournisseur;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Le montant hors fees d'une réservation (billet, assurance) est une dépense
 * d'achat, tenue à jour automatiquement avec la réservation.
 */
class ReservationDepenseTest extends TestCase
{
    private User $owner;
    private Client $client;
    private int $agencyId;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $agency = Agency::create([
            'name' => 'Achat ' . Str::random(4), 'slug' => 'achat-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $this->agencyId = $agency->id;
        $this->owner = User::create([
            'agency_id' => $agency->id, 'nom' => 'Owner', 'prenom' => 'Test', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'achat-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
        Tenant::set($agency->id, false);
        $this->client = Client::create(['agency_id' => $agency->id, 'nom' => 'Sarr', 'prenom' => 'Fatou']);
        Tenant::reset();
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function billet(array $o = []): array
    {
        return $this->postJson('/api/reservations', array_merge([
            'type' => 'billet_avion', 'client_id' => $this->client->id, 'passenger_is_client' => true,
            'montant_sous_total' => 450000, 'montant_taxes' => 25000, 'montant_total' => 475000,
            'flight_details' => ['ville_depart' => 'Dakar', 'ville_arrivee' => 'Paris', 'date_depart' => now()->addMonth()->toDateString(), 'compagnie' => 'Air Sénégal'],
        ], $o))->assertCreated()->json();
    }

    private function achat(int $reservationId): ?Depense
    {
        return Depense::withoutGlobalScopes()->where('reservation_id', $reservationId)->where('source', 'reservation')->first();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_ticket_creates_its_purchase_expense_at_the_amount_excluding_fees(): void
    {
        $r = $this->billet();
        $d = $this->achat($r['id']);

        $this->assertNotNull($d, 'La dépense d’achat est créée avec la réservation.');
        $this->assertEquals(450000, $d->montant, 'Montant hors fees (les fees restent la marge).');
        $this->assertSame('achat_billet', $d->categorie);
        $this->assertSame('paye', $d->statut);
        $this->assertSame('Air Sénégal', $d->fournisseur_nom);
        $this->assertStringContainsString('Dakar - Paris', $d->libelle);
        $this->assertSame($r['reference'], $d->reference);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_expense_follows_the_reservation_and_keeps_manual_follow_up(): void
    {
        $r = $this->billet();
        $d = $this->achat($r['id']);

        // Le suivi du règlement saisi à la main est conservé ; le montant, lui, ne se modifie pas ici
        $this->putJson("/api/depenses/{$d->id}", ['statut' => 'en_attente', 'notes' => 'À régler au consolidateur', 'montant' => 1])->assertOk();
        $d->refresh();
        $this->assertSame('en_attente', $d->statut);
        $this->assertEquals(450000, $d->montant);

        // Prix d'achat corrigé sur la réservation : la dépense suit
        $this->putJson("/api/reservations/{$r['id']}", ['montant_sous_total' => 470000, 'montant_taxes' => 25000, 'montant_total' => 495000])->assertOk();
        $d->refresh();
        $this->assertEquals(470000, $d->montant);
        $this->assertSame('en_attente', $d->statut, 'Le statut saisi à la main est conservé.');
        $this->assertSame('À régler au consolidateur', $d->notes);

        // Suppression directe refusée
        $this->deleteJson("/api/depenses/{$d->id}")->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function cancelling_the_reservation_removes_the_purchase_expense(): void
    {
        $r = $this->billet();
        $this->assertNotNull($this->achat($r['id']));
        $this->postJson("/api/reservations/{$r['id']}/annuler")->assertSuccessful();
        $this->assertNull($this->achat($r['id']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function no_expense_without_a_separate_purchase_price(): void
    {
        $hotel = $this->postJson('/api/reservations', [
            'type' => 'hotel', 'client_id' => $this->client->id, 'montant_total' => 90000, 'nombre_personnes' => 2,
            'hotel_details' => ['etablissement' => 'Hôtel Test', 'date_arrivee' => now()->addDays(5)->toDateString(), 'date_depart' => now()->addDays(7)->toDateString()],
        ])->assertCreated()->json();
        $this->assertNull($this->achat($hotel['id']), 'Hôtels et voitures : pas de prix d’achat, pas de dépense.');

        $sansAchat = $this->billet(['montant_sous_total' => 0, 'montant_taxes' => 25000, 'montant_total' => 25000]);
        $this->assertNull($this->achat($sansAchat['id']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_supplier_of_a_ticket_or_an_insurance_goes_to_its_purchase_expense(): void
    {
        Tenant::set($this->agencyId, false);
        $airFrance = Fournisseur::create(['agency_id' => $this->agencyId, 'nom' => 'Air France']);
        Tenant::reset();

        // Fournisseur enregistré (encore sans type), choisi dans la liste : il devient fournisseur de billets
        $r = $this->billet(['fournisseur_id' => $airFrance->id]);
        $this->assertSame($airFrance->id, $r['fournisseur_id']);
        $this->assertSame('Air France', $r['fournisseur_nom']);
        $this->assertSame('Air France', $this->achat($r['id'])->fournisseur_nom, 'La dépense porte le nom du fournisseur enregistré.');
        $this->assertSame('billets', $airFrance->fresh()->type);

        // « Nouveau fournisseur » : il est ajouté à la liste de l'agence, une seule fois
        $n = $this->billet(['fournisseur_nom' => '  Sénégal   Conso  ']);
        $conso = Fournisseur::withoutGlobalScopes()->where('agency_id', $this->agencyId)->where('nom', 'Sénégal Conso')->first();
        $this->assertNotNull($conso, 'Le nouveau fournisseur est enregistré.');
        $this->assertSame('billets', $conso->type, 'Pris pour un billet : fournisseur de billets.');
        $this->assertSame($conso->id, $n['fournisseur_id']);
        $this->assertSame('Sénégal Conso', $this->achat($n['id'])->fournisseur_nom);
        $encore = $this->billet(['fournisseur_nom' => 'sénégal conso']);
        $this->assertSame($conso->id, $encore['fournisseur_id'], 'Le même nom, autrement écrit, reprend le fournisseur existant.');
        $this->assertSame('Sénégal Conso', $encore['fournisseur_nom']);
        $this->assertSame(2, Fournisseur::withoutGlobalScopes()->where('agency_id', $this->agencyId)->count());

        // Changement puis retrait : la dépense suit, et reprend la compagnie sans fournisseur
        $this->putJson("/api/reservations/{$r['id']}", ['fournisseur_id' => $conso->id])->assertOk()->assertJsonPath('fournisseur_nom', 'Sénégal Conso');
        $this->assertSame('Sénégal Conso', $this->achat($r['id'])->fournisseur_nom);
        $this->putJson("/api/reservations/{$r['id']}", ['fournisseur_id' => null, 'fournisseur_nom' => null])->assertOk()
            ->assertJsonPath('fournisseur_id', null)->assertJsonPath('fournisseur_nom', null);
        $this->assertSame('Air Sénégal', $this->achat($r['id'])->fournisseur_nom);

        // Assurance
        $a = $this->postJson('/api/reservations', [
            'type' => 'assurance', 'client_id' => $this->client->id, 'passenger_is_client' => true,
            'montant_sous_total' => 30000, 'montant_taxes' => 5000, 'montant_total' => 35000,
            'fournisseur_nom' => 'AXA Assurances',
            'assurance_details' => ['libelle' => 'Assurance voyage Schengen', 'date_debut' => now()->addMonth()->toDateString()],
        ])->assertCreated()->json();
        $this->assertSame('AXA Assurances', $a['fournisseur_nom']);
        $this->assertSame('assurances', Fournisseur::withoutGlobalScopes()->find($a['fournisseur_id'])->type);
        $d = $this->achat($a['id']);
        $this->assertSame('achat_assurance', $d->categorie);
        $this->assertSame('AXA Assurances', $d->fournisseur_nom);

        // Un fournisseur qui a déjà un type le garde
        $this->postJson('/api/reservations', [
            'type' => 'assurance', 'client_id' => $this->client->id, 'passenger_is_client' => true,
            'montant_sous_total' => 30000, 'montant_total' => 30000, 'fournisseur_id' => $conso->id,
            'assurance_details' => ['libelle' => 'Assurance', 'date_debut' => now()->toDateString()],
        ])->assertCreated();
        $this->assertSame('billets', $conso->fresh()->type);

        // Le fournisseur d'une autre agence est refusé, et rien n'est enregistré
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $autre = Agency::create([
            'name' => 'Autre ' . Str::random(4), 'slug' => 'autre-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        Tenant::set($autre->id, false);
        $etranger = Fournisseur::create(['agency_id' => $autre->id, 'nom' => 'Fournisseur étranger']);
        Tenant::reset();
        $avant = \App\Models\Reservation::withoutGlobalScopes()->where('agency_id', $this->agencyId)->count();
        $this->postJson('/api/reservations', [
            'type' => 'billet_avion', 'client_id' => $this->client->id, 'passenger_is_client' => true,
            'montant_sous_total' => 1000, 'montant_total' => 1000, 'fournisseur_id' => $etranger->id,
            'flight_details' => ['ville_depart' => 'Dakar', 'ville_arrivee' => 'Paris'],
        ])->assertStatus(422)->assertJsonValidationErrors('fournisseur_id');
        $this->assertSame($avant, \App\Models\Reservation::withoutGlobalScopes()->where('agency_id', $this->agencyId)->count());

        $this->postJson('/api/reservations', [
            'type' => 'assurance', 'client_id' => $this->client->id, 'passenger_is_client' => true,
            'montant_sous_total' => 30000, 'montant_total' => 30000, 'fournisseur_nom' => str_repeat('x', 151),
            'assurance_details' => ['libelle' => 'Assurance', 'date_debut' => now()->toDateString()],
        ])->assertStatus(422)->assertJsonValidationErrors('fournisseur_nom');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_agency_suppliers_are_listed_for_every_member_and_for_no_other_agency(): void
    {
        Tenant::set($this->agencyId, false);
        $zeta = Fournisseur::create(['agency_id' => $this->agencyId, 'nom' => 'zeta voyages']); // sans type
        $sunu = Fournisseur::create(['agency_id' => $this->agencyId, 'nom' => 'Sunu Assurances', 'type' => 'assurances']);
        $allianz = Fournisseur::create(['agency_id' => $this->agencyId, 'nom' => 'Allianz', 'type' => 'assurances']);
        $senegal = Fournisseur::create(['agency_id' => $this->agencyId, 'nom' => 'Sénégal Voyages', 'type' => 'billets']);
        $dgid = Fournisseur::create(['agency_id' => $this->agencyId, 'nom' => 'DGID', 'type' => 'impots']);
        Tenant::reset();

        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $autre = Agency::create([
            'name' => 'Autre ' . Str::random(4), 'slug' => 'autre-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        Tenant::set($autre->id, false);
        Fournisseur::create(['agency_id' => $autre->id, 'nom' => 'Fournisseur de l autre agence']);
        Tenant::reset();

        // Un agent (sans accès à la page Fournisseurs) reçoit la liste pour choisir
        $agent = User::create([
            'agency_id' => $this->agencyId, 'nom' => 'Agent', 'prenom' => 'Test', 'role' => User::ROLE_AGENT, 'actif' => true,
            'email' => 'agent-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
        $this->actingAs($agent, 'sanctum');
        $f = fn ($x) => ['id' => $x->id, 'nom' => $x->nom, 'type' => $x->type, 'note' => null];
        // Un billet : les fournisseurs de billets, et ceux sans type
        $this->getJson('/api/reservations/fournisseurs?vente=billet_avion')->assertOk()
            ->assertExactJson(['data' => [$f($senegal), $f($zeta)]]);
        // Une assurance : les assureurs, et ceux sans type (ordre sans accents ni casse)
        $this->getJson('/api/reservations/fournisseurs?vente=assurance')->assertOk()
            ->assertExactJson(['data' => [$f($allianz), $f($sunu), $f($zeta)]]);
        // Sans vente précisée : tous, jamais ceux d'une autre agence
        $this->getJson('/api/reservations/fournisseurs')->assertOk()
            ->assertExactJson(['data' => [$f($allianz), $f($dgid), $f($senegal), $f($sunu), $f($zeta)]]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_supplier_has_a_type_that_filters_the_suppliers_page(): void
    {
        $axa = $this->postJson('/api/fournisseurs', ['nom' => 'AXA', 'type' => 'assurances'])->assertCreated()->json('fournisseur');
        $this->assertSame('assurances', $axa['type']);
        $this->postJson('/api/fournisseurs', ['nom' => 'DGID', 'type' => 'impots'])->assertCreated();
        $this->postJson('/api/fournisseurs', ['nom' => 'Sans type'])->assertCreated()->assertJsonPath('fournisseur.type', null);
        $this->postJson('/api/fournisseurs', ['nom' => 'X', 'type' => 'banane'])->assertStatus(422)->assertJsonValidationErrors('type');

        $this->putJson("/api/fournisseurs/{$axa['id']}", ['nom' => 'AXA', 'type' => 'autre'])->assertOk()->assertJsonPath('fournisseur.type', 'autre');

        $noms = fn ($url) => collect($this->getJson($url)->assertOk()->json('data'))->pluck('nom')->all();
        $this->assertSame(['DGID'], $noms('/api/fournisseurs?type=impots'));
        $this->assertSame(['AXA'], $noms('/api/fournisseurs?type=autre'));
        $this->assertSame(['Sans type'], $noms('/api/fournisseurs?type=aucun'));
        $this->assertCount(3, $noms('/api/fournisseurs'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function hotels_and_cars_have_their_supplier_too(): void
    {
        $h = $this->postJson('/api/reservations', ['type' => 'hotel', 'client_id' => $this->client->id, 'nombre_personnes' => 1, 'montant_total' => 300000,
            'fournisseur_nom' => 'Réceptif Teranga',
            'hotel_details' => ['etablissement' => 'Hôtel Terrou-Bi', 'date_arrivee' => '2027-01-10', 'date_depart' => '2027-01-13']])->assertCreated()->json();
        $this->assertSame('Réceptif Teranga', $h['fournisseur_nom']);
        $this->assertSame('hotels', Fournisseur::withoutGlobalScopes()->find($h['fournisseur_id'])->type);

        $v = $this->postJson('/api/reservations', ['type' => 'voiture', 'client_id' => $this->client->id, 'nombre_personnes' => 1, 'montant_total' => 90000,
            'fournisseur_nom' => 'Loc Auto Dakar',
            'car_details' => ['vehicule' => 'Toyota Corolla', 'date_prise' => '2027-01-10', 'date_restitution' => '2027-01-12']])->assertCreated()->json();
        $loueur = Fournisseur::withoutGlobalScopes()->find($v['fournisseur_id']);
        $this->assertSame('voitures', $loueur->type);

        // Changement depuis la fiche de la vente
        $this->putJson("/api/reservations/{$h['id']}", ['fournisseur_id' => null, 'fournisseur_nom' => null])->assertOk()->assertJsonPath('fournisseur_id', null);

        // La liste d'une voiture : les loueurs (et ceux sans type), plus celui de la vente modifiée même d'un autre type
        $ids = fn ($url) => collect($this->getJson($url)->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$loueur->id], $ids('/api/reservations/fournisseurs?vente=voiture'));
        $this->assertEqualsCanonicalizing([$loueur->id, $h['fournisseur_id']], $ids("/api/reservations/fournisseurs?vente=voiture&inclure={$h['fournisseur_id']}"));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_manager_modifies_a_supplier_from_a_sale_and_its_new_name_follows_everywhere(): void
    {
        $r = $this->billet(['fournisseur_nom' => 'Senegal Conso']);
        $id = $r['fournisseur_id'];
        Tenant::set($this->agencyId, false);
        Fournisseur::create(['agency_id' => $this->agencyId, 'nom' => 'Allianz', 'type' => 'assurances']);
        $manuelle = Depense::create(['agency_id' => $this->agencyId, 'date_depense' => now()->toDateString(), 'categorie' => 'autre', 'libelle' => 'Frais',
            'fournisseur_nom' => 'Senegal Conso', 'montant' => 1000, 'statut' => 'paye']);
        Tenant::reset();

        $this->patchJson("/api/reservations/fournisseurs/{$id}", ['nom' => '  Sénégal  Conso ', 'type' => 'autre'])->assertOk()
            ->assertExactJson(['data' => ['id' => $id, 'nom' => 'Sénégal Conso', 'type' => 'autre']]);
        $this->assertSame('Sénégal Conso', $this->getJson("/api/reservations/{$r['id']}")->assertOk()->json('fournisseur_nom'), 'La vente prend le nouveau nom.');
        $this->assertSame('Sénégal Conso', $this->achat($r['id'])->fournisseur_nom, "La dépense d'achat aussi.");
        $this->assertSame('Sénégal Conso', $manuelle->fresh()->fournisseur_nom, 'Et les dépenses saisies à son nom.');

        // Deux fournisseurs ne portent pas le même nom ; le type doit exister
        $this->patchJson("/api/reservations/fournisseurs/{$id}", ['nom' => 'allianz', 'type' => 'billets'])->assertStatus(422)->assertJsonValidationErrors('nom');
        $this->patchJson("/api/reservations/fournisseurs/{$id}", ['nom' => 'X', 'type' => 'banane'])->assertStatus(422)->assertJsonValidationErrors('type');

        // Un agent le modifie aussi ; une autre agence ne voit pas celui-ci
        $agent = User::create([
            'agency_id' => $this->agencyId, 'nom' => 'Agent', 'prenom' => 'Test', 'role' => User::ROLE_AGENT, 'actif' => true,
            'email' => 'agent-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
        $this->actingAs($agent, 'sanctum');
        $this->patchJson("/api/reservations/fournisseurs/{$id}", ['nom' => 'Sénégal Conso', 'type' => 'billets'])->assertOk()->assertJsonPath('data.type', 'billets');

        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $autre = Agency::create([
            'name' => 'Autre ' . Str::random(4), 'slug' => 'autre-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $proprio = User::create([
            'agency_id' => $autre->id, 'nom' => 'Autre', 'prenom' => 'Owner', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'autre-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
        $this->actingAs($proprio, 'sanctum');
        $this->patchJson("/api/reservations/fournisseurs/{$id}", ['nom' => 'Pirate', 'type' => 'billets'])->assertNotFound();
        $this->assertSame('Sénégal Conso', Fournisseur::withoutGlobalScopes()->find($id)->nom);
    }
}
