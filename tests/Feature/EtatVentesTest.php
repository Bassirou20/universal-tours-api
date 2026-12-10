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
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** État des ventes du mois (Excel) et marge du tableau de bord : responsables seulement. */
class EtatVentesTest extends TestCase
{
    private Agency $a;
    private User $owner;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        $this->a = $this->agence();
        $this->owner = $this->membre($this->a, User::ROLE_OWNER);
        $this->agent = $this->membre($this->a, User::ROLE_AGENT);

        Tenant::set($this->a->id, false);
        $client = Client::create(['agency_id' => $this->a->id, 'nom' => 'Sarr', 'prenom' => 'Fatou', 'telephone' => '770000001']);
        $hotel = fn (array $v) => tap(Reservation::create($v + ['agency_id' => $this->a->id, 'client_id' => $client->id, 'type' => Reservation::TYPE_HOTEL,
            'reference' => 'EV-' . Str::random(6)]), fn ($r) => $r->hotelDetails()->create(['agency_id' => $this->a->id, 'etablissement' => 'Hôtel ' . $r->id,
            'date_arrivee' => now()->addDays(10)->toDateString(), 'date_depart' => now()->addDays(12)->toDateString()]));

        // Vente avec marge connue, facturée et en partie payée (espèces + Wave)
        $vendue = $hotel(['reference' => 'EV1-' . Str::random(5), 'statut' => Reservation::STATUT_CONFIRME, 'montant_sous_total' => 280000, 'montant_taxes' => 20000, 'montant_total' => 300000]);
        $f = Facture::create(['agency_id' => $this->a->id, 'reservation_id' => $vendue->id, 'numero' => 'F-' . Str::random(6), 'date_facture' => now()->toDateString(),
            'montant_sous_total' => 280000, 'montant_taxes' => 20000, 'montant_total' => 300000, 'statut' => 'emis']);
        $f->paiements()->create(['agency_id' => $this->a->id, 'montant' => 100000, 'mode_paiement' => 'especes', 'date_paiement' => now()->toDateString(), 'statut' => 'recu']);
        $f->paiements()->create(['agency_id' => $this->a->id, 'montant' => 50000, 'mode_paiement' => 'wave', 'date_paiement' => now()->toDateString(), 'statut' => 'recu']);
        // Vente saisie au seul prix de vente : marge inconnue, sans facture
        $hotel(['reference' => 'EV2-' . Str::random(5), 'statut' => Reservation::STATUT_CONFIRME, 'montant_sous_total' => 120000, 'montant_taxes' => 0, 'montant_total' => 120000]);
        // Ni l'annulée, ni le devis, ni la vente du mois précédent ne comptent
        $hotel(['statut' => Reservation::STATUT_ANNULE, 'montant_sous_total' => 90000, 'montant_taxes' => 10000, 'montant_total' => 100000]);
        $hotel(['statut' => Reservation::STATUT_EN_ATTENTE, 'montant_sous_total' => 90000, 'montant_taxes' => 10000, 'montant_total' => 100000]);
        $hotel(['statut' => Reservation::STATUT_CONFIRME, 'montant_sous_total' => 90000, 'montant_taxes' => 10000, 'montant_total' => 100000])
            ->forceFill(['created_at' => now()->startOfMonth()->subDays(3)])->saveQuietly();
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

        return Agency::create(['name' => 'Ventes ' . $p, 'slug' => 'ventes-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'plan' => Agency::PLAN_STANDARD,
            'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
    }

    private function membre(Agency $a, string $role): User
    {
        return User::create(['agency_id' => $a->id, 'nom' => 'N', 'prenom' => $role, 'role' => $role, 'actif' => true,
            'email' => 'ventes-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
    }

    private function feuille($reponse)
    {
        $chemin = tempnam(sys_get_temp_dir(), 'etat') . '.xlsx';
        file_put_contents($chemin, $reponse->streamedContent());

        return IOFactory::load($chemin)->getActiveSheet();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_dashboard_shows_the_month_margin_to_managers_only(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $m = $this->getJson('/api/dashboard')->assertOk()->json('kpis.marge_mois');
        $this->assertSame(2, $m['nombre']);
        $this->assertEquals(420000, $m['ventes']);
        $this->assertEquals(20000, $m['marge'], 'Seuls les frais connus comptent dans la marge.');
        $this->assertSame(1, $m['sans_marge']);

        $this->actingAs($this->agent, 'sanctum');
        $this->assertNull($this->getJson('/api/dashboard')->assertOk()->json('kpis.marge_mois'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_manager_downloads_the_sales_report_of_the_month(): void
    {
        $mois = now()->format('Y-m');
        $this->actingAs($this->agent, 'sanctum');
        $this->get("/api/rapports/etat-ventes?mois={$mois}", ['Accept' => 'application/json'])->assertForbidden();

        $this->actingAs($this->owner, 'sanctum');
        $this->getJson('/api/rapports/etat-ventes?mois=2026-13')->assertStatus(422);
        $r = $this->get("/api/rapports/etat-ventes?mois={$mois}")->assertOk()->assertDownload("etat-des-ventes-{$mois}.xlsx");
        $sh = $this->feuille($r);

        $this->assertSame($this->a->name, $sh->getCell('A1')->getValue());
        $this->assertStringStartsWith('ÉTAT DES VENTES : ', $sh->getCell('A4')->getValue());
        $this->assertSame("Prix d'achat", $sh->getCell('J6')->getValue());
        $this->assertSame("Frais de l'agence", $sh->getCell('K6')->getValue());

        // Deux ventes du mois, dans l'ordre de saisie
        $this->assertSame('Fatou Sarr', $sh->getCell('D7')->getValue());
        $this->assertEquals(280000, $sh->getCell('J7')->getValue());
        $this->assertEquals(20000, $sh->getCell('K7')->getValue());
        $this->assertEquals(300000, $sh->getCell('L7')->getValue());
        $this->assertEquals(100000, $sh->getCell('M7')->getValue(), 'Espèces');
        $this->assertEquals(50000, $sh->getCell('O7')->getValue(), 'Wave / Orange Money');
        $this->assertEquals(150000, $sh->getCell('R7')->getValue(), 'Reste dû');

        $this->assertNull($sh->getCell('K8')->getValue(), 'Marge inconnue : frais laissés vides.');
        $this->assertSame('Sans facture : à trier', $sh->getCell('S8')->getValue());

        $this->assertSame('TOTAL', $sh->getCell('A9')->getValue());
        $this->assertSame('=SUM(L7:L8)', $sh->getCell('L9')->getValue());
        $this->assertEquals(420000, $sh->getCell('L9')->getCalculatedValue());

        // Une autre agence ne voit aucune de ces ventes
        $autre = $this->membre($this->agence(), User::ROLE_OWNER);
        $this->actingAs($autre, 'sanctum');
        $vide = $this->feuille($this->get("/api/rapports/etat-ventes?mois={$mois}")->assertOk());
        $this->assertSame('TOTAL', $vide->getCell('A7')->getValue());
    }
}
