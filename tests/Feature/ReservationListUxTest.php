<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Liste des réservations : recherche multi-critères, compteurs par statut,
 * filtre « impayées », tri par départ ; et résumé de la fiche client.
 */
class ReservationListUxTest extends TestCase
{
    private User $owner;
    private Client $client;
    private string $nom;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $agency = Agency::create([
            'name' => 'Liste ' . Str::random(4), 'slug' => 'liste-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $this->owner = User::create([
            'agency_id' => $agency->id, 'nom' => 'Owner', 'prenom' => 'Test', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'liste-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
        $this->nom = 'Ndiaye' . Str::upper(Str::random(4));
        Tenant::set($agency->id, false);
        $this->client = Client::create(['agency_id' => $agency->id, 'nom' => $this->nom, 'prenom' => 'Aminata', 'telephone' => '771234567']);
        Tenant::reset();
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function billet(string $vers, string $depart, string $pnr, array $o = []): array
    {
        return $this->postJson('/api/reservations', array_merge([
            'type' => 'billet_avion', 'client_id' => $this->client->id, 'passenger_is_client' => true,
            'montant_sous_total' => 400000, 'montant_taxes' => 20000, 'montant_total' => 420000,
            'flight_details' => ['ville_depart' => 'Dakar', 'ville_arrivee' => $vers, 'date_depart' => $depart, 'compagnie' => 'Air Test', 'pnr' => $pnr],
        ], $o))->assertCreated()->json();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function search_finds_by_full_name_pnr_city_and_spaced_phone(): void
    {
        $pnr = 'P' . Str::upper(Str::random(5));
        $a = $this->billet('Istanbul', now()->addDays(20)->toDateString(), $pnr);
        $this->billet('Casablanca', now()->addDays(40)->toDateString(), 'Q' . Str::upper(Str::random(5)));

        $ids = fn (string $q) => array_column($this->getJson('/api/reservations?per_page=50&search=' . urlencode($q))->assertOk()->json('data'), 'id');

        $this->assertCount(2, $ids("Aminata {$this->nom}"), 'Prénom et nom ensemble.');
        $this->assertCount(2, $ids("{$this->nom} Aminata"), 'Dans n’importe quel ordre.');
        $this->assertSame([$a['id']], $ids($pnr), 'Par PNR.');
        $this->assertSame([$a['id']], $ids("{$this->nom} Istanbul"), 'Nom + ville d’arrivée.');
        $this->assertCount(2, $ids('77 123 45 67'), 'Téléphone saisi avec des espaces.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function counts_unpaid_filter_and_departure_sort(): void
    {
        $loin = $this->billet('Paris', now()->addDays(60)->toDateString(), 'L' . Str::upper(Str::random(5)));
        $proche = $this->billet('Abidjan', now()->addDays(5)->toDateString(), 'C' . Str::upper(Str::random(5)));
        $passe = $this->billet('Bamako', now()->subDays(10)->toDateString(), 'B' . Str::upper(Str::random(5)));

        // Une réservation entièrement payée, une annulée
        $this->postJson("/api/reservations/{$loin['id']}/encaisser", ['montant' => 420000, 'mode_paiement' => 'especes'])->assertSuccessful();
        $this->postJson("/api/reservations/{$passe['id']}/annuler")->assertSuccessful();

        $base = '/api/reservations?per_page=50&search=' . urlencode($this->nom);
        $res = $this->getJson($base)->assertOk();
        $this->assertSame(2, $res->json('counts.confirmee'));
        $this->assertSame(1, $res->json('counts.annulee'));
        $this->assertSame(1, $res->json('impayes.nombre'), 'Payée et annulée ne comptent pas.');
        $this->assertEquals(420000, $res->json('impayes.reste'));

        $this->assertSame([$proche['id']], array_column($this->getJson($base . '&impaye=1')->json('data'), 'id'));

        $tri = array_column($this->getJson($base . '&tri=depart')->json('data'), 'id');
        $this->assertSame([$proche['id'], $loin['id'], $passe['id']], $tri, 'À venir (le plus proche d’abord), puis passés.');
        $this->assertSame(now()->addDays(5)->toDateString(), substr($this->getJson($base . '&tri=depart')->json('data.0.depart_le'), 0, 10));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function client_summary_shows_what_is_owed_and_next_departure(): void
    {
        $paye = $this->billet('Paris', now()->addDays(30)->toDateString(), 'X' . Str::upper(Str::random(5)));
        $du = $this->billet('Rome', now()->addDays(8)->toDateString(), 'Y' . Str::upper(Str::random(5)));
        $this->postJson("/api/reservations/{$paye['id']}/encaisser", ['montant' => 420000, 'mode_paiement' => 'especes'])->assertSuccessful();
        $this->postJson("/api/reservations/{$du['id']}/encaisser", ['montant' => 100000, 'mode_paiement' => 'wave'])->assertSuccessful();

        $r = $this->getJson("/api/clients/{$this->client->id}/resume")->assertOk();
        $this->assertEquals(840000, $r->json('finances.du'));
        $this->assertEquals(520000, $r->json('finances.encaisse'));
        $this->assertEquals(320000, $r->json('finances.reste'));
        $this->assertSame(1, $r->json('a_regler.total'));
        $this->assertSame($du['id'], $r->json('a_regler.elements.0.id'));
        $this->assertEquals(320000, $r->json('a_regler.elements.0.reste'));
        $this->assertSame($du['id'], $r->json('prochain_depart.id'), 'Le départ le plus proche.');
        $this->assertSame(2, $r->json('reservations.total'));
    }
}
