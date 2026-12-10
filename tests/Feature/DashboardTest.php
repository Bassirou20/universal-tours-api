<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\Reservation;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Tableau de bord : chiffres calculés sur les paiements réels (et non sur un
 * statut de facture), relances, prochains départs, isolation par agence.
 */
class DashboardTest extends TestCase
{
    private function agencyWithOwner(): array
    {
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $agency = Agency::create([
            'name' => 'Dash ' . Str::random(4), 'slug' => 'dash-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $owner = User::create([
            'agency_id' => $agency->id, 'nom' => 'Owner', 'prenom' => 'Dash', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'dash-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
        return [$agency, $owner];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function figures_come_from_payments_and_unpaid_invoices(): void
    {
        [$agency, $owner] = $this->agencyWithOwner();
        Tenant::set($agency->id, false);
        $client = Client::create(['agency_id' => $agency->id, 'nom' => 'Sarr', 'prenom' => 'Fatou', 'telephone' => '770000001']);
        $res = Reservation::create([
            'agency_id' => $agency->id, 'client_id' => $client->id, 'type' => Reservation::TYPE_HOTEL,
            'reference' => 'DASH-' . Str::random(6), 'statut' => Reservation::STATUT_CONFIRME, 'montant_total' => 300000,
        ]);
        $res->hotelDetails()->create(['agency_id' => $agency->id, 'etablissement' => 'Hôtel Test',
            'date_arrivee' => now()->addDays(3)->toDateString(), 'date_depart' => now()->addDays(5)->toDateString()]);

        // Facture partiellement payée au statut « emis » (cas réel du parcours encaisser)
        $f = Facture::create(['agency_id' => $agency->id, 'reservation_id' => $res->id, 'numero' => 'F-' . Str::random(6),
            'date_facture' => now()->subDays(40)->toDateString(), 'montant_sous_total' => 300000, 'montant_taxes' => 0,
            'montant_total' => 300000, 'statut' => 'emis']);
        $f->paiements()->create(['agency_id' => $agency->id, 'montant' => 100000, 'mode_paiement' => 'especes',
            'date_paiement' => now()->toDateString(), 'statut' => 'recu']);
        // Facture soldée : ne doit pas être à relancer
        $g = Facture::create(['agency_id' => $agency->id, 'reservation_id' => $res->id, 'numero' => 'G-' . Str::random(6),
            'date_facture' => now()->toDateString(), 'montant_sous_total' => 50000, 'montant_taxes' => 0,
            'montant_total' => 50000, 'statut' => 'paye_totalement']);
        $g->paiements()->create(['agency_id' => $agency->id, 'montant' => 50000, 'mode_paiement' => 'wave',
            'date_paiement' => now()->toDateString(), 'statut' => 'recu']);
        Tenant::reset();

        $this->actingAs($owner, 'sanctum');
        $body = $this->getJson('/api/dashboard')->assertOk()->json();

        $this->assertEquals(150000, $body['kpis']['encaisse_mois']);
        $this->assertEquals(200000, $body['kpis']['reste_a_encaisser']);
        $this->assertSame(1, $body['kpis']['factures_non_soldees']);
        $this->assertSame(1, $body['kpis']['reservations_mois']);
        $this->assertSame(1, $body['kpis']['clients_total']);

        $this->assertCount(1, $body['a_faire']['relances']);
        $this->assertSame($f->id, $body['a_faire']['relances'][0]['id']);
        $this->assertEquals(200000, $body['a_faire']['relances'][0]['reste']);
        $this->assertSame('Fatou Sarr', $body['a_faire']['relances'][0]['client']);
        $this->assertSame(40, $body['a_faire']['relances'][0]['jours']);

        $this->assertCount(1, $body['a_faire']['departs']);
        $this->assertSame('Hôtel Test', $body['a_faire']['departs'][0]['detail']);

        $serie = $body['series']['encaissements_12_mois'];
        $this->assertCount(12, $serie);
        $this->assertEquals(150000, end($serie)['value']);

        // Une autre agence ne voit rien de tout cela
        [, $other] = $this->agencyWithOwner();
        $this->actingAs($other, 'sanctum');
        $vide = $this->getJson('/api/dashboard')->assertOk()->json();
        $this->assertEquals(0, $vide['kpis']['encaisse_mois']);
        $this->assertSame([], $vide['a_faire']['relances']);
    }
}
