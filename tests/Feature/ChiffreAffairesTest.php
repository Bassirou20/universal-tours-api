<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\DemandeVisa;
use App\Models\DemandeVisaDemandeur;
use App\Models\Facture;
use App\Models\Reservation;
use App\Models\User;
use App\Services\VentesDuMois;
use App\Support\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Chiffre d'affaires mois par mois et année par année : mêmes ventes et mêmes règles que le
 * tableau de bord et l'état des ventes, pour les responsables seulement.
 */
class ChiffreAffairesTest extends TestCase
{
    private Agency $agency;
    private User $owner;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        $this->agency = $this->agence('CA');
        $this->owner = $this->membre($this->agency, User::ROLE_OWNER);
        Tenant::set($this->agency->id, false);
        $this->client = Client::create(['agency_id' => $this->agency->id, 'nom' => 'Ndiaye', 'prenom' => 'Awa']);
        Tenant::reset();
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(string $nom): Agency
    {
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        return Agency::create([
            'name' => $nom . ' ' . Str::random(4), 'slug' => Str::lower($nom) . '-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
    }

    private function membre(Agency $a, string $role): User
    {
        return User::create([
            'agency_id' => $a->id, 'nom' => 'Membre', 'prenom' => 'Test', 'role' => $role, 'actif' => true,
            'email' => 'ca-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
    }

    /** Une vente enregistrée à une date donnée. */
    private function resa(string $date, array $o, int $agencyId = 0, string $statut = Reservation::STATUT_CONFIRME): Reservation
    {
        $agencyId = $agencyId ?: $this->agency->id;
        Tenant::set($agencyId, false);
        $client = $agencyId === $this->agency->id ? $this->client : Client::create(['agency_id' => $agencyId, 'nom' => 'X']);
        $r = Reservation::create($o + [
            'agency_id' => $agencyId, 'client_id' => $client->id, 'type' => Reservation::TYPE_BILLET_AVION,
            'reference' => 'CA-' . Str::random(6), 'statut' => $statut,
        ]);
        $r->forceFill(['created_at' => Carbon::parse($date . ' 10:00:00')])->saveQuietly();
        Tenant::reset();

        return $r;
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function revenue_by_month_and_by_year_matches_the_sales_of_the_dashboard(): void
    {
        $an = now()->year;
        $janvier = "$an-01";

        // Janvier : un billet (frais connus), un hôtel au seul prix de vente (marge inconnue), un visa
        // pour deux personnes ; une vente annulée et la vente d'une autre agence ne comptent pas
        $this->resa("$janvier-10", ['montant_sous_total' => 400000, 'montant_taxes' => 50000, 'montant_total' => 450000]);
        $this->resa("$janvier-15", ['type' => Reservation::TYPE_HOTEL, 'montant_sous_total' => 200000, 'montant_taxes' => 0, 'montant_total' => 200000]);
        $this->resa("$janvier-20", ['montant_total' => 999999], 0, Reservation::STATUT_ANNULE);
        $this->resa("$janvier-21", ['montant_total' => 777777], $this->agence('Autre')->id);
        Tenant::set($this->agency->id, false);
        $visa = DemandeVisa::create(['agency_id' => $this->agency->id, 'client_id' => $this->client->id, 'reference' => 'VIS-' . Str::random(5),
            'pays_destination' => 'France', 'statut' => DemandeVisa::STATUT_CONSTITUTION, 'frais_service' => 10000, 'montant_total' => 120000]);
        foreach ([1, 2] as $p) {
            DemandeVisaDemandeur::create(['agency_id' => $this->agency->id, 'demande_visa_id' => $visa->id, 'position' => $p, 'nom' => "Demandeur $p"]);
        }
        $visa->forceFill(['created_at' => Carbon::parse("$janvier-12 09:00:00")])->saveQuietly();
        Tenant::reset();

        // L'an dernier, en juin
        $this->resa(($an - 1) . '-06-05', ['montant_sous_total' => 270000, 'montant_taxes' => 30000, 'montant_total' => 300000]);

        $this->actingAs($this->owner, 'sanctum');
        $body = $this->getJson('/api/rapports/chiffre-affaires')->assertOk()->json();

        $this->assertSame($an, $body['annee']);
        $this->assertSame([$an, $an - 1], $body['annees']);
        $this->assertCount(12, $body['mois']);
        $j = $body['mois'][0];
        $this->assertSame($janvier, $j['mois']);
        $this->assertSame(3, $j['ventes']);
        $this->assertEquals(770000, $j['chiffre']);
        $this->assertEquals(70000, $j['marge'], 'Frais du billet, et frais du visa pour deux personnes.');
        $this->assertSame(1, $j['sans_marge'], "L'hôtel au seul prix de vente.");

        // Mêmes chiffres que les lignes de l'état des ventes et de la carte « Vendu ce mois »
        Tenant::set($this->agency->id, false);
        $l = VentesDuMois::lignes(Carbon::parse("$janvier-01"), Carbon::parse("$janvier-01")->endOfMonth());
        Tenant::reset();
        $this->assertSame($l->count(), $j['ventes']);
        $this->assertEquals(round($l->sum('total'), 2), $j['chiffre']);
        $this->assertEquals(round($l->whereNotNull('frais')->sum('frais'), 2), $j['marge']);
        $this->assertSame($l->whereNull('frais')->count(), $j['sans_marge']);

        // Année par année
        $annees = collect($body['par_annee'])->keyBy('annee');
        $this->assertEquals(300000, $annees[$an - 1]['chiffre']);
        $this->assertEquals(30000, $annees[$an - 1]['marge']);
        $this->assertSame(1, $annees[$an - 1]['ventes']);
        $this->assertEquals($body['total']['chiffre'], $annees[$an]['chiffre'], "Le total de l'année est la somme de ses mois.");

        // Une autre année
        $avant = $this->getJson('/api/rapports/chiffre-affaires?annee=' . ($an - 1))->assertOk()->json();
        $this->assertEquals(300000, $avant['mois'][5]['chiffre']);
        $this->assertEquals(300000, $avant['total']['chiffre']);
        $this->assertFalse($avant['mois'][11]['a_venir']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function cash_received_counts_in_the_month_it_was_received(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $r = $this->postJson('/api/reservations', ['type' => 'hotel', 'client_id' => $this->client->id, 'nombre_personnes' => 1, 'montant_total' => 150000,
            'hotel_details' => ['etablissement' => 'H', 'date_arrivee' => '2027-01-10', 'date_depart' => '2027-01-13']])->assertCreated();
        $f = (int) Facture::withoutGlobalScopes()->where('reservation_id', $r->json('id'))->value('id');
        $this->postJson("/api/factures/{$f}/paiements", ['montant' => 60000, 'mode_paiement' => 'especes'])->assertSuccessful();

        $m = $this->getJson('/api/rapports/chiffre-affaires')->assertOk()->json('mois.' . (now()->month - 1));
        $this->assertSame(now()->format('Y-m'), $m['mois']);
        $this->assertEquals(60000, $m['encaisse']);
        $this->assertEquals(150000, $m['chiffre']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function only_managers_see_the_revenue(): void
    {
        $this->actingAs($this->membre($this->agency, User::ROLE_AGENT), 'sanctum');
        $this->getJson('/api/rapports/chiffre-affaires')->assertForbidden();
        $this->actingAs($this->owner, 'sanctum');
        $this->getJson('/api/rapports/chiffre-affaires?annee=abc')->assertStatus(422);
    }
}
