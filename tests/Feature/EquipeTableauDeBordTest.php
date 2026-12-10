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
 * Bloc « Équipe » du tableau de bord : ce que chaque membre a vendu, encaissé et
 * ajouté dans le mois. Responsables seulement, limité à l'agence, et le total de
 * l'équipe est égal aux cartes « Vendu ce mois » et « Encaissé ce mois ».
 */
class EquipeTableauDeBordTest extends TestCase
{
    private Agency $a;
    private User $owner;
    private User $agent;
    private User $ancien;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        $this->a = $this->agence();
        $this->owner = $this->membre($this->a, User::ROLE_OWNER, 'Awa');
        $this->agent = $this->membre($this->a, User::ROLE_AGENT, 'Moussa');
        $this->ancien = $this->membre($this->a, User::ROLE_AGENT, 'Ibou', false);
        $this->membre($this->a, User::ROLE_AGENT, 'Fatou', false); // désactivée, rien fait : pas affichée

        Tenant::set($this->a->id, false);
        $par = fn ($modele, ?User $u) => tap($modele, fn ($m) => $m->forceFill(['created_by' => $u?->id])->saveQuietly());
        $par(Client::create(['agency_id' => $this->a->id, 'nom' => 'Sarr', 'prenom' => 'Aminata']), $this->agent);
        $par(Client::create(['agency_id' => $this->a->id, 'nom' => 'Fall', 'prenom' => 'Ousmane']), $this->owner);
        $client = $par(Client::create(['agency_id' => $this->a->id, 'nom' => 'Ba', 'prenom' => 'Khady']), null);

        $hotel = fn (array $v, ?User $u) => $par(Reservation::create($v + ['agency_id' => $this->a->id, 'client_id' => $client->id, 'type' => Reservation::TYPE_HOTEL,
            'reference' => 'EQ-' . Str::random(6), 'montant_sous_total' => 0, 'montant_taxes' => 0]), $u);

        $vente = $hotel(['statut' => Reservation::STATUT_CONFIRME, 'montant_total' => 300000], $this->agent);
        $hotel(['statut' => Reservation::STATUT_CONFIRME, 'montant_total' => 120000], $this->owner);
        $hotel(['statut' => Reservation::STATUT_CONFIRME, 'montant_total' => 80000], null);          // d'avant le suivi des auteurs
        $hotel(['statut' => Reservation::STATUT_EN_ATTENTE, 'montant_total' => 50000], $this->agent); // un devis n'est pas une vente
        $hotel(['statut' => Reservation::STATUT_CONFIRME, 'montant_total' => 100000], $this->agent)   // le mois dernier
            ->forceFill(['created_at' => now()->startOfMonth()->subDays(3)])->saveQuietly();

        $f = Facture::create(['agency_id' => $this->a->id, 'reservation_id' => $vente->id, 'numero' => 'F-' . Str::random(6), 'date_facture' => now()->toDateString(),
            'montant_sous_total' => 300000, 'montant_taxes' => 0, 'montant_total' => 300000, 'statut' => 'emis']);
        $payer = fn (float $m, User $u, string $statut = 'recu') => $f->paiements()->create(['agency_id' => $this->a->id, 'montant' => $m, 'mode_paiement' => 'especes',
            'date_paiement' => now()->toDateString(), 'statut' => $statut, 'user_id' => $u->id]);
        $payer(100000, $this->agent);
        $payer(50000, $this->owner);
        $payer(20000, $this->ancien);
        $payer(40000, $this->agent, 'annule'); // un paiement annulé ne compte pas
        Tenant::reset();

        // Une autre agence : rien ne doit en sortir
        $autre = $this->agence();
        $chef = $this->membre($autre, User::ROLE_OWNER, 'Autre');
        Tenant::set($autre->id, false);
        $c = Client::create(['agency_id' => $autre->id, 'nom' => 'Diop', 'prenom' => 'Modou']);
        $r = Reservation::create(['agency_id' => $autre->id, 'client_id' => $c->id, 'type' => Reservation::TYPE_HOTEL, 'reference' => 'EQX-' . Str::random(5),
            'statut' => Reservation::STATUT_CONFIRME, 'montant_sous_total' => 0, 'montant_taxes' => 0, 'montant_total' => 999000]);
        $r->forceFill(['created_by' => $chef->id])->saveQuietly();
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

        return Agency::create(['name' => 'Equipe ' . $p, 'slug' => 'equipe-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'plan' => Agency::PLAN_STANDARD,
            'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
    }

    private function membre(Agency $a, string $role, string $prenom, bool $actif = true): User
    {
        return User::create(['agency_id' => $a->id, 'nom' => 'Ndiaye', 'prenom' => $prenom, 'role' => $role, 'actif' => $actif,
            'email' => 'equipe-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
    }

    private function chiffres(array $ligne): array
    {
        return [$ligne['ventes'], (float) $ligne['vendu'], (float) $ligne['encaisse'], $ligne['clients']];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function each_member_sees_what_they_sold_collected_and_added_this_month(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $r = $this->getJson('/api/dashboard/equipe')->assertOk()->json();

        $this->assertSame(now()->format('Y-m'), $r['mois']);
        $this->assertSame(['Moussa', 'Awa', 'Ibou'], array_column($r['membres'], 'prenom'), 'Rangés par montant vendu ; une désactivée qui n\'a rien fait n\'apparaît pas.');
        [$moussa, $awa, $ibou] = $r['membres'];
        $this->assertSame([1, 300000.0, 100000.0, 1], $this->chiffres($moussa), 'Le devis, le paiement annulé et la vente du mois dernier ne comptent pas.');
        $this->assertSame([1, 120000.0, 50000.0, 1], $this->chiffres($awa));
        $this->assertSame([0, 0.0, 20000.0, 0], $this->chiffres($ibou));
        $this->assertFalse($ibou['actif']);
        $this->assertSame([1, 80000.0, 0.0, 1], $this->chiffres($r['sans_auteur']), 'Ce qui n\'a pas d\'auteur connu est compté à part.');
        $this->assertSame([3, 500000.0, 170000.0, 3], $this->chiffres($r['total']));

        // Nom et photo seulement : ni email ni rôle
        $this->assertSame(['id', 'prenom', 'nom', 'photo_url', 'actif', 'ventes', 'vendu', 'encaisse', 'clients'], array_keys($moussa));
        $this->assertStringNotContainsString('@test.local', json_encode($r));
        $this->assertStringNotContainsString('999000', json_encode($r), 'Rien d\'une autre agence.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_team_total_matches_the_dashboard_cards(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $total = $this->getJson('/api/dashboard/equipe')->assertOk()->json('total');
        $kpis = $this->getJson('/api/dashboard')->assertOk()->json('kpis');

        $this->assertEquals($kpis['marge_mois']['ventes'], $total['vendu']);
        $this->assertSame($kpis['marge_mois']['nombre'], $total['ventes']);
        $this->assertEquals($kpis['encaisse_mois'], $total['encaisse']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function last_month_can_be_read_too(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $mois = now()->startOfMonth()->subMonthNoOverflow()->format('Y-m');
        $r = $this->getJson('/api/dashboard/equipe?mois=' . $mois)->assertOk()->json();

        $this->assertSame($mois, $r['mois']);
        $moussa = collect($r['membres'])->firstWhere('prenom', 'Moussa');
        $this->assertSame([1, 100000.0, 0.0, 0], $this->chiffres($moussa));
        $this->assertNull($r['sans_auteur']);

        $this->getJson('/api/dashboard/equipe?mois=2026-13')->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function agents_cannot_see_their_colleagues_figures(): void
    {
        $this->actingAs($this->agent, 'sanctum');
        $this->getJson('/api/dashboard/equipe')->assertForbidden();
    }
}
