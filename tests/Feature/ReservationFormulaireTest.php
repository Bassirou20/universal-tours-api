<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Ce qu'envoie le formulaire billet / assurance sur un seul écran. */
class ReservationFormulaireTest extends TestCase
{
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $a = Agency::create(['name' => 'Form', 'slug' => 'form-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $u = User::create(['agency_id' => $a->id, 'nom' => 'O', 'prenom' => 'T', 'role' => User::ROLE_OWNER, 'actif' => true, 'email' => 'form-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        Tenant::set($a->id, false);
        $this->client = Client::create(['agency_id' => $a->id, 'nom' => 'Diop', 'prenom' => 'Awa']);
        Tenant::reset();
        $this->actingAs($u, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_quote_owes_nothing_until_it_is_confirmed(): void
    {
        $r = $this->postJson('/api/reservations', [
            'type' => 'assurance', 'client_id' => $this->client->id, 'as_devis' => true, 'nombre_personnes' => 1,
            'montant_sous_total' => 20000, 'montant_taxes' => 5000, 'montant_total' => 25000,
            'assurance_details' => ['libelle' => 'Schengen', 'date_debut' => now()->addMonth()->toDateString()],
            // Assuré avec un seul nom : le prénom n'est pas exigé
            'passenger_is_client' => false, 'passenger' => ['nom' => 'Sow'],
        ])->assertCreated()->json();
        $this->assertSame('en_attente', $r['statut']);
        $f = Facture::withoutGlobalScopes()->where('reservation_id', $r['id'])->firstOrFail();
        $this->assertSame('brouillon', $f->statut, 'Un devis ne doit rien tant que le client n\'a pas accepté.');
        $achat = fn () => \App\Models\Depense::withoutGlobalScopes()->where('reservation_id', $r['id'])->count();
        $this->assertSame(0, $achat(), "Un devis n'a encore rien coûté.");

        $this->postJson("/api/reservations/{$r['id']}/confirmer")->assertOk();
        $this->assertSame('emis', $f->fresh()->statut);
        $this->assertSame(1, $achat(), "Confirmé : l'achat apparaît dans les dépenses.");
        $this->assertSame(1, Facture::withoutGlobalScopes()->where('reservation_id', $r['id'])->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function editing_a_ticket_keeps_every_passenger_and_allows_an_unknown_route(): void
    {
        $r = $this->postJson('/api/reservations', [
            'type' => 'billet_avion', 'client_id' => $this->client->id, 'nombre_personnes' => 2,
            'montant_sous_total' => 300000, 'montant_taxes' => 20000, 'montant_total' => 320000,
            'flight_details' => ['ville_depart' => null, 'ville_arrivee' => null, 'pnr' => null],
            'passenger_is_client' => true, 'passengers' => [['nom' => 'Ndiaye']],
        ])->assertCreated()->json();
        $this->assertSame(2, $r['nombre_personnes'] ?? \App\Models\Reservation::withoutGlobalScopes()->find($r['id'])->nombre_personnes);

        // La modification renvoie la liste complète des passagers et un trajet encore vide
        $this->putJson("/api/reservations/{$r['id']}", [
            'type' => 'billet_avion', 'montant_sous_total' => 300000, 'montant_taxes' => 20000, 'montant_total' => 320000, 'nombre_personnes' => 2,
            'ville_depart' => null, 'ville_arrivee' => null, 'date_depart' => null, 'date_arrivee' => null, 'compagnie' => 'Air Sénégal', 'classe' => null, 'pnr' => null,
            'passengers' => [['nom' => 'Diop', 'prenom' => 'Awa'], ['nom' => 'Ndiaye', 'prenom' => null]],
        ])->assertOk();
        $noms = \App\Models\Participant::withoutGlobalScopes()->where('reservation_id', $r['id'])->where('role', 'passenger')->whereNull('deleted_at')->pluck('nom')->sort()->values()->all();
        $this->assertSame(['Diop', 'Ndiaye'], $noms);
    }
}
