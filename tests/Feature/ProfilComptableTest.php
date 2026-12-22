<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\Participant;
use App\Models\Reservation;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 2026-12-22 : profil Comptable (l'argent ; le reste en lecture ; pas de devis)
 * et un PNR par passager sur les billets.
 */
class ProfilComptableTest extends TestCase
{
    private User $owner;
    private User $agent;
    private User $comptable;
    private Client $c;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $a = Agency::create(['name' => 'Compta ' . Str::random(4), 'slug' => 'compta-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'phone' => '338000000',
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $mk = fn ($r) => User::create(['agency_id' => $a->id, 'nom' => $r, 'prenom' => 'T', 'role' => $r, 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password')]);
        [$this->owner, $this->agent, $this->comptable] = [$mk('owner'), $mk('agent'), $mk('comptable')];
        Tenant::set($a->id, false);
        $this->c = Client::create(['nom' => 'Diop', 'prenom' => 'Awa', 'telephone' => '+221 77 000 00 11']);
        Tenant::reset();
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    /** @return array{id:int, f:int} */
    private function resa(): array
    {
        $r = $this->postJson('/api/reservations', ['type' => 'hotel', 'client_id' => $this->c->id, 'nombre_personnes' => 1, 'montant_total' => 100000,
            'hotel_details' => ['etablissement' => 'H', 'date_arrivee' => '2027-01-10', 'date_depart' => '2027-01-13']])->assertCreated();

        return ['id' => $r->json('id'), 'f' => (int) Facture::withoutGlobalScopes()->where('reservation_id', $r->json('id'))->value('id')];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_accountant_handles_the_money_and_only_reads_the_rest(): void
    {
        $r = $this->resa();
        $this->actingAs($this->comptable, 'sanctum');

        // Consulte les opérations
        $this->getJson('/api/clients')->assertOk();
        $this->getJson("/api/reservations/{$r['id']}")->assertOk();
        // Sans les modifier
        $this->postJson('/api/clients', ['nom' => 'Sow'])->assertStatus(403)->assertJsonPath('message', fn ($m) => str_contains($m, 'Comptable'));
        $this->putJson("/api/reservations/{$r['id']}", ['montant_total' => 1])->assertStatus(403);
        $this->postJson("/api/reservations/{$r['id']}/annuler", ['motif' => 'x'])->assertStatus(403);
        // Les devis ne lui sont pas ouverts, même en lecture
        $this->getJson('/api/cotations')->assertStatus(403);
        $this->assertSame([], $this->getJson('/api/search?q=Diop')->assertOk()->json('cotations'));
        // Ni dans ses rappels
        $this->assertSame([], $this->getJson('/api/rappels')->assertOk()->json('rappels.cotations'));
        // L'équipe et les réglages restent aux responsables
        $this->postJson('/api/users', ['nom' => 'X', 'email' => 'x-' . Str::random(6) . '@test.local', 'role' => 'agent'])->assertStatus(403);

        // L'argent : encaisser, corriger, annuler avec motif, dépenses, chiffres
        $p = $this->postJson("/api/factures/{$r['f']}/paiements", ['montant' => 40000, 'mode_paiement' => 'especes'])->assertCreated()->json('paiement.id');
        $this->postJson("/api/paiements/{$p}/annuler", ['motif' => 'Saisi deux fois'])->assertOk()->assertJsonPath('paiement.statut', 'annule');
        $this->postJson('/api/depenses', ['date_depense' => now()->toDateString(), 'categorie' => 'transport', 'libelle' => 'Taxi', 'montant' => 5000])->assertCreated();
        $this->getJson('/api/rapports/chiffre-affaires')->assertOk();
        $this->getJson('/api/rapports/etat-ventes')->assertOk();
        $this->assertNotNull($this->getJson('/api/dashboard')->json('kpis.marge_mois'));

        // L'agent, lui, n'a toujours pas les chiffres de l'agence
        $this->actingAs($this->agent, 'sanctum');
        $this->getJson('/api/rapports/chiffre-affaires')->assertStatus(403);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_manager_can_give_the_accountant_profile(): void
    {
        $u = $this->postJson('/api/users', ['nom' => 'Fall', 'email' => 'fall-' . Str::lower(Str::random(6)) . '@test.local', 'role' => 'comptable'])->assertCreated();
        $this->assertSame('comptable', User::withoutGlobalScopes()->find($u->json('data.id') ?? $u->json('user.id') ?? $u->json('id'))?->role);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function each_passenger_has_his_own_pnr(): void
    {
        $r = $this->postJson('/api/reservations', [
            'type' => 'billet_avion', 'client_id' => $this->c->id, 'nombre_personnes' => 2,
            'montant_sous_total' => 300000, 'montant_taxes' => 20000, 'montant_total' => 320000,
            'flight_details' => ['ville_depart' => 'Dakar', 'ville_arrivee' => 'Paris'],
            'passenger_is_client' => true, 'client_pnr' => ' abc123 ', 'passengers' => [['nom' => 'Ndiaye', 'pnr' => 'xyz789']],
        ])->assertCreated()->json();

        $pnrs = fn () => Participant::withoutGlobalScopes()->where('reservation_id', $r['id'])->where('role', 'passenger')->orderBy('nom')->pluck('pnr', 'nom')->all();
        $vol = fn () => Reservation::withoutGlobalScopes()->find($r['id'])->flightDetails()->value('pnr');
        $this->assertSame(['Diop' => 'ABC123', 'Ndiaye' => 'XYZ789'], $pnrs());
        $this->assertSame('ABC123, XYZ789', $vol(), 'Le vol garde la liste des PNR pour la recherche et les exports.');
        $this->getJson('/api/reservations?search=XYZ789')->assertOk()->assertJsonPath('data.0.id', $r['id']);

        // Modification : chaque passager garde le sien ; un seul PNR pour tous devient celui du vol
        $this->putJson("/api/reservations/{$r['id']}", [
            'type' => 'billet_avion', 'montant_sous_total' => 300000, 'montant_taxes' => 20000, 'montant_total' => 320000, 'nombre_personnes' => 2,
            'passengers' => [['nom' => 'Diop', 'prenom' => 'Awa', 'pnr' => 'QQQ111'], ['nom' => 'Ndiaye', 'pnr' => 'qqq111']],
        ])->assertOk();
        $this->assertSame(['Diop' => 'QQQ111', 'Ndiaye' => 'QQQ111'], $pnrs());
        $this->assertSame('QQQ111', $vol());

        // Plus aucun PNR : le vol n'en garde pas un ancien
        $this->putJson("/api/reservations/{$r['id']}", [
            'type' => 'billet_avion', 'montant_sous_total' => 300000, 'montant_taxes' => 20000, 'montant_total' => 320000, 'nombre_personnes' => 2,
            'passengers' => [['nom' => 'Diop', 'prenom' => 'Awa'], ['nom' => 'Ndiaye']],
        ])->assertOk();
        $this->assertNull($vol());
    }
}
