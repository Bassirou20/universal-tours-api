<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\ClientAvoir;
use App\Models\Depense;
use App\Models\Facture;
use App\Models\Inscription;
use App\Models\Notification;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Module Voyages : places, prix figés, facture unique, argent rendu, départ annulé,
 * séparation des réservations et des agences.
 */
class VoyageTest extends TestCase
{
    private Agency $agence;
    private User $owner;
    private User $agent;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        [$this->agence, $this->owner, $this->agent, $this->client] = $this->agence();
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(): array
    {
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $a = Agency::create([
            'name' => 'Voyage ' . Str::random(4), 'slug' => 'voyage-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $mk = fn (string $role) => User::create([
            'agency_id' => $a->id, 'nom' => ucfirst($role), 'prenom' => 'Test', 'role' => $role, 'actif' => true,
            'email' => $role . '-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
        $owner = $mk(User::ROLE_OWNER);
        $agent = $mk(User::ROLE_AGENT);
        Tenant::set($a->id, false);
        $c = Client::create(['agency_id' => $a->id, 'nom' => 'Sarr', 'prenom' => 'Fatou', 'telephone' => '770000001']);
        Tenant::reset();

        return [$a, $owner, $agent, $c];
    }

    private function voyage(array $o = []): array
    {
        return $this->postJson('/api/voyages', array_merge([
            'categorie' => 'Excursion', 'nom' => 'Îles du Saloum', 'inclus' => "Transport\nDéjeuner",
            'tarifs' => [
                ['libelle' => 'Adulte', 'prix' => 15000, 'personnes' => 1],
                ['libelle' => 'Couple', 'prix' => 25000, 'personnes' => 2],
                ['libelle' => 'Bébé', 'prix' => 0, 'personnes' => 0],
            ],
        ], $o))->assertCreated()->json();
    }

    private function depart(array $v, array $o = []): array
    {
        return $this->postJson("/api/voyages/{$v['id']}/departs", array_merge([
            'date_depart' => now()->addDays(20)->toDateString(), 'places' => 5,
        ], $o))->assertCreated()->json();
    }

    private function inscrire(array $d, array $quantites, array $o = [])
    {
        $lignes = [];
        foreach ($quantites as $libelle => $q) {
            $lignes[] = ['tarif_id' => collect($d['tarifs'])->firstWhere('libelle', $libelle)['id'], 'quantite' => $q];
        }

        return $this->postJson('/api/inscriptions', array_merge(['depart_id' => $d['id'], 'client_id' => $this->client->id, 'lignes' => $lignes], $o));
    }

    private function facture(int $inscriptionId): Facture
    {
        return Facture::withoutGlobalScopes()->where('inscription_id', $inscriptionId)->sole();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function an_inscription_is_not_a_reservation_and_has_one_invoice(): void
    {
        $avant = Reservation::withoutGlobalScopes()->count();
        $d = $this->depart($this->voyage());
        $i = $this->inscrire($d, ['Adulte' => 2, 'Bébé' => 1], ['acompte' => ['montant' => 10000, 'mode_paiement' => 'wave'],
            'voyageurs' => [['nom' => 'Sarr', 'prenom' => 'Fatou'], ['nom' => 'Sarr', 'prenom' => 'Awa']]])->assertCreated()->json();

        $this->assertSame($avant, Reservation::withoutGlobalScopes()->count());
        $this->assertStringStartsWith($this->agence->ref_prefix . '-INS-', $i['reference']);
        $this->assertEquals(2, $i['nb_places'], 'Un bébé ne prend pas de place.');
        $this->assertEquals(30000, $i['montant_total']);
        $this->assertEquals(20000, $i['reste']);
        $this->assertCount(2, $i['voyageurs']);
        $f = $this->facture($i['id']);
        $this->assertNull($f->reservation_id);
        $this->assertSame('paye_partiellement', $f->statut);

        $this->postJson("/api/inscriptions/{$i['id']}/encaisser", ['montant' => 20000, 'mode_paiement' => 'especes'])->assertCreated()->assertJsonPath('reste', 0);
        $this->assertSame('paye_totalement', $this->facture($i['id'])->statut);
        // Les collègues sont prévenus, pas l'auteur
        $types = fn (User $u) => Notification::withoutGlobalScopes()->where('user_id', $u->id)->pluck('type')->all();
        $this->assertContains('inscription_created', $types($this->agent));
        $this->assertContains('invoice_paid', $types($this->agent));
        $this->assertSame([], $types($this->owner));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_seat_is_never_sold_twice(): void
    {
        $d = $this->depart($this->voyage());
        $this->inscrire($d, ['Couple' => 2])->assertCreated(); // 4 places sur 5
        $this->inscrire($d, ['Couple' => 1])->assertStatus(422)->assertJson(['code' => 'complet', 'restantes' => 1]);
        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = $q->sql; });
        $this->inscrire($d, ['Adulte' => 1])->assertCreated();
        $this->assertTrue(collect($sql)->contains(fn ($s) => str_contains($s, '`voyage_departs`') && str_contains($s, 'for update')), 'Le départ est verrouillé.');
        $this->assertTrue(collect($sql)->contains(fn ($s) => str_contains($s, '`agencies`') && str_contains($s, 'for update')), "L'agence est verrouillée.");
        $this->inscrire($d, ['Adulte' => 1])->assertStatus(422)->assertJsonPath('message', 'Ce départ est complet.');
        $this->inscrire($d, ['Bébé' => 1])->assertCreated(); // sans place

        // Le détail et la liste disent la même chose
        $this->getJson("/api/departs/{$d['id']}")->assertOk()->assertJson(['prises' => 5, 'restantes' => 0]);
        $this->assertSame(0, $this->getJson('/api/departs')->json('data.0.restantes'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_double_click_creates_one_inscription(): void
    {
        $d = $this->depart($this->voyage());
        $a = $this->inscrire($d, ['Adulte' => 1], ['cle' => 'abc-1', 'acompte' => ['montant' => 5000, 'mode_paiement' => 'wave']])->assertCreated()->json();
        $b = $this->inscrire($d, ['Adulte' => 1], ['cle' => 'abc-1', 'acompte' => ['montant' => 5000, 'mode_paiement' => 'wave']])->assertCreated()->json();
        $this->assertSame($a['id'], $b['id']);
        $this->assertEquals(5000, $b['paye']);
        $this->assertSame(1, Inscription::withoutGlobalScopes()->where('depart_id', $d['id'])->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_price_comes_from_the_server_and_is_frozen(): void
    {
        $v = $this->voyage();
        $d = $this->depart($v, ['prix' => [(string) $v['tarifs'][0]['id'] => 18000]]);
        $id = $v['tarifs'][0]['id'];
        $i = $this->postJson('/api/inscriptions', ['depart_id' => $d['id'], 'client_id' => $this->client->id,
            'lignes' => [['tarif_id' => $id, 'quantite' => 1, 'prix_unitaire' => 1]], 'montant_total' => 1])->assertCreated()->json();
        $this->assertEquals(18000, $i['montant_total'], 'Prix propre au départ, jamais celui envoyé par le navigateur.');

        // Le tarif change : l'inscription garde son prix, même quand on ajoute une personne
        $v['tarifs'][0]['prix'] = 99000;
        $this->putJson("/api/voyages/{$v['id']}", ['tarifs' => $v['tarifs']])->assertOk();
        $this->putJson("/api/departs/{$d['id']}", ['prix' => []])->assertOk();
        $this->getJson("/api/inscriptions/{$i['id']}")->assertJsonPath('montant_total', 18000);
        $this->putJson("/api/inscriptions/{$i['id']}", ['lignes' => [['id' => $i['lignes'][0]['id'], 'quantite' => 2], ['tarif_id' => $v['tarifs'][1]['id'], 'quantite' => 1]]])
            ->assertOk()->assertJsonPath('montant_total', 18000 * 2 + 25000)->assertJsonPath('nb_places', 4);
        $this->assertEquals(61000, (float) $this->facture($i['id'])->montant_total);

        // Tarif d'un autre voyage refusé
        $autre = $this->voyage(['nom' => 'Autre']);
        $this->postJson('/api/inscriptions', ['depart_id' => $d['id'], 'client_id' => $this->client->id, 'lignes' => [['tarif_id' => $autre['tarifs'][0]['id'], 'quantite' => 1]]])->assertStatus(422);
        // Un tarif utilisé n'est pas effacé mais retiré de la vente
        $this->putJson("/api/voyages/{$v['id']}", ['tarifs' => [$v['tarifs'][1]]])->assertOk();
        $this->assertDatabaseHas('voyage_tarifs', ['id' => $id, 'actif' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function discount_and_payments_have_limits(): void
    {
        $d = $this->depart($this->voyage());
        $this->inscrire($d, ['Adulte' => 1], ['remise' => 20000])->assertStatus(422);
        $this->inscrire($d, ['Adulte' => 1], ['acompte' => ['montant' => 16000, 'mode_paiement' => 'wave']])->assertStatus(422);
        $this->assertSame(0, Inscription::withoutGlobalScopes()->where('depart_id', $d['id'])->count(), 'Rien n\'est enregistré à moitié.');

        $i = $this->inscrire($d, ['Adulte' => 1], ['remise' => 5000])->assertCreated()->json();
        $this->assertEquals(10000, $i['montant_total']);
        $f = $this->facture($i['id']);
        $this->postJson("/api/inscriptions/{$i['id']}/encaisser", ['montant' => 10001, 'mode_paiement' => 'wave'])->assertStatus(422);
        $this->postJson("/api/factures/{$f->id}/paiements", ['montant' => 10001, 'mode_paiement' => 'wave'])->assertStatus(422);
        $p = $this->postJson("/api/factures/{$f->id}/paiements", ['montant' => 10000, 'mode_paiement' => 'wave'])->assertCreated()->json('paiement.id');
        $this->putJson("/api/paiements/{$p}", ['montant' => 12000])->assertStatus(422);

        // La facture ne se supprime ni ne s'annule à part
        $this->deleteJson("/api/factures/{$f->id}")->assertStatus(422);
        $this->postJson("/api/factures/{$f->id}/annuler")->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function lowering_below_what_was_paid_becomes_a_credit_without_double_counting(): void
    {
        $d = $this->depart($this->voyage());
        $i = $this->inscrire($d, ['Adulte' => 3], ['acompte' => ['montant' => 45000, 'mode_paiement' => 'wave']])->assertCreated()->json();
        $l = $i['lignes'][0]['id'];
        $this->putJson("/api/inscriptions/{$i['id']}", ['lignes' => [['id' => $l, 'quantite' => 1]]])->assertStatus(422)->assertJson(['code' => 'trop_percu', 'montant' => 30000]);
        $this->getJson("/api/inscriptions/{$i['id']}")->assertJsonPath('nb_places', 3);

        $r = $this->putJson("/api/inscriptions/{$i['id']}", ['lignes' => [['id' => $l, 'quantite' => 1]], 'avoir_confirme' => true])->assertOk()->json();
        $this->assertEquals(15000, $r['montant_total']);
        $this->assertEquals(15000, $r['paye']);
        $this->assertEquals(0, $r['reste']);
        $this->assertSame('paye_totalement', $this->facture($i['id'])->statut);
        $this->assertEquals(30000, $this->getJson("/api/clients/{$this->client->id}/solde-avoir")->json('solde'));
        $this->assertEquals(15000, $this->getJson('/api/dashboard')->json('kpis.encaisse_mois'));

        // Le client revient à 3 : il doit 30 000, payés avec son avoir ; l'encaissé revient à 45 000
        $this->putJson("/api/inscriptions/{$i['id']}", ['lignes' => [['id' => $r['lignes'][0]['id'], 'quantite' => 3]]])->assertOk()->assertJsonPath('reste', 30000);
        $this->postJson("/api/inscriptions/{$i['id']}/encaisser", ['montant' => 30000, 'mode_paiement' => 'avoir'])->assertCreated()->assertJsonPath('reste', 0);
        $this->assertEquals(0, $this->getJson("/api/clients/{$this->client->id}/solde-avoir")->json('solde'));
        $this->assertEquals(45000, $this->getJson('/api/dashboard')->json('kpis.encaisse_mois'));

        // Les paiements déjà rendus en partie sont protégés
        foreach (Paiement::withoutGlobalScopes()->where('facture_id', $this->facture($i['id'])->id)->pluck('id') as $p) {
            $this->deleteJson("/api/paiements/{$p}")->assertStatus(422);
            $this->putJson("/api/paiements/{$p}", ['montant' => 1])->assertStatus(422);
        }
        $avoir = ClientAvoir::withoutGlobalScopes()->where('client_id', $this->client->id)->where('type', 'depot')->value('id');
        $this->deleteJson("/api/avoirs/{$avoir}")->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function cancelling_frees_the_seat_keeps_the_penalty_and_returns_the_rest(): void
    {
        $d = $this->depart($this->voyage());
        $i = $this->inscrire($d, ['Adulte' => 2], ['acompte' => ['montant' => 20000, 'mode_paiement' => 'wave']])->assertCreated()->json();
        $url = "/api/inscriptions/{$i['id']}/annuler";
        $this->postJson($url, ['penalite' => 40000])->assertStatus(422);
        $this->postJson($url, ['penalite' => 5000])->assertStatus(422)->assertJson(['code' => 'retour_requis', 'montant' => 15000]);
        $this->postJson($url, ['penalite' => 5000, 'retour' => 'remboursement'])->assertStatus(422);
        $this->getJson("/api/inscriptions/{$i['id']}")->assertJsonPath('statut', 'inscrit');

        $r = $this->postJson($url, ['penalite' => 5000, 'retour' => 'remboursement', 'mode_remboursement' => 'wave', 'motif' => 'Maladie'])->assertOk()->json();
        $this->assertSame('annulee', $r['statut']);
        $this->assertEquals(5000, $r['montant_du']);
        $this->assertEquals(5000, $r['paye']);
        $this->assertEquals(30000, $r['montant_total'], 'Le prix convenu reste visible.');
        $this->assertSame('paye_totalement', $this->facture($i['id'])->statut);
        $this->assertEquals(5, $this->getJson("/api/departs/{$d['id']}")->json('restantes'));
        $this->assertEquals(0, $this->getJson("/api/clients/{$this->client->id}/solde-avoir")->json('solde'));
        $this->assertEquals(5000, $this->getJson('/api/dashboard')->json('kpis.encaisse_mois'));
        $this->postJson($url)->assertStatus(422);
        $this->putJson("/api/inscriptions/{$i['id']}", ['notes' => 'x'])->assertStatus(422);

        // Sans paiement ni pénalité : la facture est annulée
        $j = $this->inscrire($d, ['Adulte' => 1])->assertCreated()->json();
        $this->postJson("/api/inscriptions/{$j['id']}/annuler")->assertOk();
        $this->assertSame('annule', $this->facture($j['id'])->statut);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function waiting_list_is_confirmed_when_a_seat_is_free(): void
    {
        $d = $this->depart($this->voyage(), ['places' => 1]);
        $a = $this->inscrire($d, ['Adulte' => 1])->assertCreated()->json();
        $b = $this->inscrire($d, ['Adulte' => 1], ['liste_attente' => true])->assertCreated()->json();
        $this->assertSame('attente', $b['statut']);
        $this->assertNull($b['facture'], 'Pas de facture en liste d\'attente.');
        $this->postJson("/api/inscriptions/{$b['id']}/encaisser", ['montant' => 1000, 'mode_paiement' => 'wave'])->assertStatus(422);
        $this->postJson("/api/inscriptions/{$b['id']}/confirmer")->assertStatus(422);

        $this->postJson("/api/inscriptions/{$a['id']}/annuler")->assertOk();
        $this->assertTrue(Notification::withoutGlobalScopes()->where('user_id', $this->agent->id)->where('type', 'place_liberee')->exists());
        $this->postJson("/api/inscriptions/{$b['id']}/confirmer")->assertOk()->assertJsonPath('statut', 'inscrit')->assertJsonPath('reste', 15000);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function departures_protect_their_inscriptions(): void
    {
        $v = $this->voyage();
        $d = $this->depart($v);
        $i = $this->inscrire($d, ['Adulte' => 4], ['acompte' => ['montant' => 60000, 'mode_paiement' => 'wave']])->assertCreated()->json();
        $this->putJson("/api/departs/{$d['id']}", ['places' => 3])->assertStatus(422);
        $this->deleteJson("/api/departs/{$d['id']}")->assertStatus(422);
        $this->deleteJson("/api/voyages/{$v['id']}")->assertStatus(422);

        // Un agent ne peut pas dépasser le nombre de places prévu
        $this->actingAs($this->agent, 'sanctum');
        $this->putJson("/api/departs/{$d['id']}", ['places' => 9])->assertStatus(403);
        $this->putJson("/api/departs/{$d['id']}", ['places' => null])->assertStatus(403);
        $this->actingAs($this->owner, 'sanctum');
        $this->putJson("/api/departs/{$d['id']}", ['places' => 9])->assertOk()->assertJsonPath('restantes', 5);

        // Fermé, date limite, passé
        $this->putJson("/api/departs/{$d['id']}", ['statut' => 'ferme'])->assertOk();
        $this->inscrire($d, ['Adulte' => 1])->assertStatus(422);
        $limite = $this->depart($v, ['date_limite' => now()->subDay()->toDateString()]);
        $this->inscrire($limite, ['Adulte' => 1])->assertStatus(422);
        $passe = $this->depart($v, ['date_depart' => now()->subDay()->toDateString()]);
        $this->inscrire($passe, ['Adulte' => 1])->assertStatus(422);

        // Départ annulé : rien n'est perdu, l'inscription se reporte au même prix
        $this->postJson("/api/departs/{$d['id']}/annuler", ['motif' => 'Météo'])->assertOk()->assertJsonPath('statut', 'annule');
        $this->getJson("/api/inscriptions/{$i['id']}")->assertJsonPath('statut', 'inscrit')->assertJsonPath('paye', 60000);
        $petit = $this->depart($v, ['places' => 2]);
        $this->postJson("/api/inscriptions/{$i['id']}/deplacer", ['depart_id' => $petit['id']])->assertStatus(422)->assertJson(['code' => 'complet']);
        $grand = $this->depart($v, ['date_depart' => now()->addDays(40)->toDateString(), 'places' => 10]);
        $this->postJson("/api/inscriptions/{$i['id']}/deplacer", ['depart_id' => $grand['id']])->assertOk()
            ->assertJsonPath('depart.id', $grand['id'])->assertJsonPath('paye', 60000)->assertJsonPath('montant_total', 60000);
        $this->assertEquals(6, $this->getJson("/api/departs/{$grand['id']}")->json('restantes'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function dates_are_created_with_the_trip_and_in_series(): void
    {
        $v = $this->voyage(['premier_depart' => ['date_depart' => now()->addDays(3)->toDateString(), 'places' => 12]]);
        $this->assertCount(1, $v['departs']);
        $this->assertSame(12, $v['departs'][0]['restantes']);
        $this->postJson('/api/voyages', ['categorie' => 'x', 'nom' => 'x', 'tarifs' => [['libelle' => 'A', 'prix' => 1, 'personnes' => 1]],
            'premier_depart' => ['date_depart' => now()->subDay()->toDateString()]])->assertStatus(422);

        // Chaque semaine, 4 fois ; la date déjà prise n'est pas doublée
        $debut = now()->addDays(3);
        $r = $this->postJson("/api/voyages/{$v['id']}/departs", ['date_depart' => $debut->toDateString(), 'date_retour' => $debut->copy()->addDay()->toDateString(),
            'places' => 20, 'repetition' => ['frequence' => 'semaine', 'fois' => 4]])->assertCreated()->json();
        $this->assertSame(3, $r['crees']);
        $dates = collect($this->getJson("/api/voyages/{$v['id']}")->json('departs'));
        $this->assertSame([0, 7, 14, 21], $dates->map(fn ($d) => (int) $debut->copy()->startOfDay()->diffInDays($d['date_depart']))->all());
        $this->assertSame($debut->copy()->addDays(22)->toDateString(), $dates->last()['date_retour']);
        $this->postJson("/api/voyages/{$v['id']}/departs", ['date_depart' => $debut->toDateString(), 'repetition' => ['frequence' => 'semaine', 'fois' => 2]])->assertStatus(422);
        $this->postJson("/api/voyages/{$v['id']}/departs", ['date_depart' => $debut->toDateString(), 'repetition' => ['frequence' => 'jour', 'fois' => 2]])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_agency_keeps_its_own_hook_for_announcements(): void
    {
        $v = $this->voyage(['accroche' => 'On vous emmène au Saloum !']);
        $this->assertSame('On vous emmène au Saloum !', $v['accroche']);
        $this->putJson("/api/voyages/{$v['id']}", ['accroche' => str_repeat('a', 201)])->assertStatus(422);
        $this->putJson("/api/voyages/{$v['id']}", ['accroche' => null])->assertOk()->assertJsonPath('accroche', null)->assertJsonCount(3, 'tarifs');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function each_agent_has_a_whatsapp_number_the_agency_can_forbid(): void
    {
        $this->actingAs($this->agent, 'sanctum');
        $this->putJson('/api/profile', ['telephone' => 'abc'])->assertStatus(422);
        $this->putJson('/api/profile', ['telephone' => '77 123 45 67'])->assertOk()->assertJsonPath('user.telephone', '77 123 45 67');
        $this->assertSame('77 123 45 67', $this->getJson('/api/me')->json('telephone'));
        $this->putJson('/api/profile', ['nom' => 'Autre'])->assertOk()->assertJsonPath('user.telephone', '77 123 45 67');

        $this->actingAs($this->owner, 'sanctum');
        $this->putJson("/api/users/{$this->agent->id}", ['telephone' => '+221 78 000 00 00'])->assertOk();
        $this->assertSame('+221 78 000 00 00', $this->agent->fresh()->telephone);

        $this->assertTrue($this->getJson('/api/agency/me')->json('voyage_reglages.numero_agent'));
        $this->patchJson('/api/agency/me', ['voyage_reglages' => ['categories' => ['Oumrah'], 'delai_heures' => 72, 'numero_agent' => false]])->assertOk();
        $this->assertFalse($this->getJson('/api/agency/me')->json('voyage_reglages.numero_agent'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function old_events_and_packages_are_taken_over_once_and_reservations_refuse_them(): void
    {
        Tenant::set($this->agence->id, false);
        $mk = fn (string $nom, float $prix, bool $actif = true) => \App\Models\Produit::create(['type' => 'evenement', 'nom' => $nom, 'prix_base' => $prix, 'actif' => $actif]);
        $circuit = $mk('Circuit test', 125000);
        $goree = $mk('Excursion Gorée', 15000);
        $hors = $mk('Sortie test', 12333, false);
        $meme = $mk('Îles du Saloum', 9000);
        $f = fn (array $o) => \App\Models\Forfait::create($o + ['nombre_max_personnes' => 2, 'actif' => true]);
        $solo = $f(['nom' => 'Solo', 'type' => 'solo', 'prix' => 25000, 'event_id' => $circuit->id]);
        $fam = $f(['nom' => 'Famille', 'type' => 'famille', 'prix_adulte' => 15000, 'prix_enfant' => 8000, 'event_id' => $goree->id]);
        $couple = $f(['nom' => 'Couple', 'type' => 'couple', 'prix' => 35000, 'event_id' => $goree->id, 'actif' => false]);
        $essai = $f(['nom' => 'zz', 'type' => 'solo', 'prix' => 1, 'event_id' => $goree->id]);
        Tenant::reset();
        $existant = $this->voyage(); // même nom que « Îles du Saloum »

        $args = ['agence' => $this->agence->id, '--rattacher' => ["{$solo->id}:{$goree->id}"], '--ignorer' => [$essai->id]];
        Artisan::call('voyages:reprendre', $args + ['--simuler' => true]);
        $this->assertSame(1, $this->getJson('/api/voyages')->json('total'), 'La simulation n\'écrit rien.');
        Artisan::call('voyages:reprendre', $args);
        Artisan::call('voyages:reprendre', $args);

        $v = collect($this->getJson('/api/voyages')->json('data'));
        $this->assertCount(4, $v, 'Relancée, la reprise ne double rien.');
        $t = fn (string $nom) => collect($v->firstWhere('nom', $nom)['tarifs'])->map(fn ($x) => [$x['libelle'], (float) $x['prix'], $x['personnes'], $x['actif']])->all();
        $this->assertSame([['Adulte', 15000.0, 1, true], ['Solo', 25000.0, 1, true], ['Enfant', 8000.0, 1, true], ['Couple', 35000.0, 2, false]], $t('Excursion Gorée'));
        $this->assertSame([['Par personne', 125000.0, 1, true]], $t('Circuit test'));
        $this->assertSame('Circuit', $v->firstWhere('nom', 'Circuit test')['categorie']);
        $this->assertFalse($v->firstWhere('nom', 'Sortie test')['actif']);
        $this->assertCount(3, $t('Îles du Saloum'), 'Le voyage déjà créé n\'est pas touché.');
        $this->assertSame([4, 4], [\App\Models\Produit::withoutGlobalScopes()->where('agency_id', $this->agence->id)->count(), \App\Models\Forfait::withoutGlobalScopes()->where('agency_id', $this->agence->id)->count()], 'Rien n\'est effacé.');

        foreach (['evenement', 'forfait'] as $type) {
            $this->postJson('/api/reservations', ['type' => $type, 'client_id' => $this->client->id, 'produit_id' => $goree->id, 'forfait_id' => $fam->id, 'nombre_personnes' => 1, 'montant_total' => 1])
                ->assertStatus(422)->assertJsonValidationErrors('type');
        }
        $this->assertNotNull($hors); $this->assertNotNull($meme); $this->assertNotNull($couple); $this->assertNotNull($existant);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function inscriptions_of_a_cancelled_departure_are_listed_to_handle(): void
    {
        $d = $this->depart($this->voyage());
        $a = $this->inscrire($d, ['Adulte' => 1])->assertCreated()->json();
        $this->inscrire($d, ['Adulte' => 1])->assertCreated();
        $this->assertSame(0, $this->getJson('/api/inscriptions')->json('a_traiter'));
        $this->postJson("/api/departs/{$d['id']}/annuler")->assertOk();
        $this->assertSame(2, $this->getJson('/api/inscriptions')->json('a_traiter'));
        $this->postJson("/api/inscriptions/{$a['id']}/annuler")->assertOk();
        $r = $this->getJson('/api/inscriptions?a_traiter=1')->json();
        $this->assertSame([1, 1], [$r['a_traiter'], $r['total']]);
        $this->assertSame('Adulte (1)', $r['data'][0]['detail']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function expenses_give_the_profit_of_a_departure(): void
    {
        $d = $this->depart($this->voyage());
        $this->inscrire($d, ['Adulte' => 4])->assertCreated();
        $this->postJson('/api/depenses', ['date_depense' => now()->toDateString(), 'categorie' => 'transport', 'libelle' => 'Bus', 'montant' => 25000, 'depart_id' => $d['id']])->assertCreated();
        $b = $this->getJson("/api/departs/{$d['id']}")->json('bilan');
        $this->assertEquals([60000, 0, 60000, 25000, 35000], [$b['vendu'], $b['encaisse'], $b['reste'], $b['couts'], $b['benefice']]);
        $this->assertSame(1, $this->getJson("/api/depenses?depart_id={$d['id']}")->json('total'));
        $this->assertNull(Depense::withoutGlobalScopes()->where('depart_id', $d['id'])->value('reservation_id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function inscriptions_appear_everywhere_money_is_followed(): void
    {
        $d = $this->depart($this->voyage());
        $i = $this->inscrire($d, ['Adulte' => 2], ['voyageurs' => [['nom' => 'Zzvoyageur']], 'acompte' => ['montant' => 10000, 'mode_paiement' => 'wave']])->assertCreated()->json();

        $k = $this->getJson('/api/dashboard')->assertOk()->json();
        $this->assertEquals(20000, $k['kpis']['reste_a_encaisser']);
        $this->assertEquals(1, $k['kpis']['inscriptions_mois']);
        $this->assertEquals(0, $k['kpis']['reservations_mois']);
        $this->assertSame('Fatou Sarr', $k['a_faire']['relances'][0]['client']);

        $r = $this->getJson("/api/clients/{$this->client->id}/resume")->assertOk()->json();
        $this->assertEquals(20000, $r['finances']['reste']);
        $this->assertSame('inscription', $r['a_regler']['elements'][0]['kind']);
        $this->assertSame(1, $r['voyages']['total']);

        $this->assertSame($i['reference'], $this->getJson("/api/factures?client_id={$this->client->id}")->json('data.0.inscription.reference'));
        $this->assertSame(1, $this->getJson("/api/factures?search={$i['reference']}")->json('total'));
        $this->assertSame('Sarr', $this->getJson('/api/paiements')->json('data.0.facture.inscription.client.nom'));
        $this->assertSame($i['reference'], $this->getJson('/api/search?q=Zzvoy')->json('inscriptions.0.reference'));
        $this->assertSame('Îles du Saloum', $this->getJson('/api/search?q=Saloum')->json('voyages.0.nom'));
        $this->assertSame(1, $this->getJson('/api/inscriptions?impaye=1')->json('impayes.nombre'));

        // Notification : détail et bonne famille
        $this->actingAs($this->agent, 'sanctum');
        $n = $this->getJson('/api/notifications?groupe=voyages')->json('data.0');
        $this->getJson("/api/notifications/{$n['id']}")->assertOk()->assertJsonPath('contexte.client.nom', 'Fatou Sarr')->assertJsonPath('contexte.liens.0.url', "/inscriptions/{$i['id']}");
        $p = $this->getJson('/api/notifications?groupe=paiements')->json('data.0');
        $this->getJson("/api/notifications/{$p['id']}")->assertOk()->assertJsonPath('contexte.liens.0.label', "Ouvrir l'inscription");
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function documents_are_generated(): void
    {
        $d = $this->depart($this->voyage(), ['rendez_vous' => 'Gare routière']);
        $i = $this->inscrire($d, ['Adulte' => 2], ['remise' => 3000, 'voyageurs' => [['nom' => 'Diop', 'remarques' => 'Végétarien']]])->assertCreated()->json();
        $this->assertSame('application/pdf', $this->get("/api/departs/{$d['id']}/liste")->assertOk()->headers->get('content-type'));
        $f = $this->facture($i['id']);
        $this->assertSame('application/pdf', $this->get("/api/factures/{$f->id}/pdf")->assertOk()->headers->get('content-type'));

        $html = view('pdf.facture', ['facture' => $f->load('inscription.client', 'inscription.depart.voyage', 'inscription.lignes', 'inscription.voyageurs', 'paiements'),
            'pay' => ['paid' => 0, 'remaining' => 27000, 'percent' => 0, 'total' => 27000], 'logoPath' => null, 'agency' => $this->agence])->render();
        foreach (['Îles du Saloum', 'Adulte', 'Remise', $i['reference'], 'Fatou Sarr'] as $t) {
            $this->assertStringContainsString($t, $html);
        }
        Tenant::set($this->agence->id, false);
        $liste = view('pdf.depart_liste', ['depart' => \App\Models\VoyageDepart::find($d['id'])->load('voyage', 'inscriptions.client', 'inscriptions.lignes', 'inscriptions.voyageurs'), 'agency' => $this->agence, 'logoPath' => null])->render();
        $this->assertStringContainsString('Végétarien', $liste);
        $this->assertStringNotContainsString('27 000', $liste, 'Pas de prix sur la liste du guide.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_agency_is_warned_once_about_unpaid_seats_and_keeps_them(): void
    {
        $this->patchJson('/api/agency/me', ['voyage_reglages' => ['categories' => ['Safari', 'Oumrah', 'safari'], 'delai_heures' => 24]])->assertOk();
        $this->assertSame(['Safari', 'Oumrah'], $this->getJson('/api/agency/me')->json('voyage_reglages.categories'));

        $d = $this->depart($this->voyage());
        $i = $this->inscrire($d, ['Adulte' => 1])->assertCreated()->json();
        $paye = $this->inscrire($d, ['Adulte' => 1], ['acompte' => ['montant' => 1000, 'mode_paiement' => 'wave']])->assertCreated()->json();
        $scan = fn () => Artisan::call('voyages:scan-places', ['--agency' => $this->agence->id]);
        $alertes = fn () => Notification::withoutGlobalScopes()->where('user_id', $this->owner->id)->where('type', 'inscription_sans_acompte')->get();

        app('auth')->forgetGuards();
        \Illuminate\Support\Facades\Mail::fake();
        $scan();
        $this->assertCount(0, $alertes());
        $this->travel(25)->hours();
        // Faite par l'agent : l'e-mail lui arrive, et au propriétaire, une seule fois
        Inscription::withoutGlobalScopes()->find($i['id'])->forceFill(['created_by' => $this->agent->id])->saveQuietly();
        $scan();
        $scan();
        $this->assertCount(1, $alertes());
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\RappelsMail::class, 2);
        foreach ([$this->owner, $this->agent] as $u) {
            \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\RappelsMail::class, fn ($m) => $m->hasTo($u->email)
                && $m->envelope()->subject === 'Aucun acompte reçu : Fatou Sarr' && str_contains($m->render(), "/inscriptions/{$i['id']}"));
        }
        $this->assertSame($i['id'], $alertes()[0]->data['inscription_id']);
        $this->assertSame('inscrit', Inscription::withoutGlobalScopes()->find($i['id'])->statut, 'La place n\'est jamais libérée toute seule.');
        $this->assertNotSame($i['id'], $paye['id']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function another_agency_sees_and_touches_nothing(): void
    {
        $v = $this->voyage();
        $d = $this->depart($v);
        $i = $this->inscrire($d, ['Adulte' => 1])->assertCreated()->json();
        [, $autre, , $clientB] = $this->agence();
        Tenant::reset();
        $this->actingAs($autre, 'sanctum');

        $this->assertSame(0, $this->getJson('/api/voyages')->json('total'));
        $this->assertSame(0, $this->getJson('/api/departs')->json('total'));
        $this->assertSame(0, $this->getJson('/api/inscriptions')->json('total'));
        foreach (["/api/voyages/{$v['id']}", "/api/departs/{$d['id']}", "/api/departs/{$d['id']}/liste", "/api/inscriptions/{$i['id']}"] as $u) {
            $this->getJson($u)->assertNotFound();
        }
        $this->putJson("/api/voyages/{$v['id']}", ['nom' => 'x'])->assertNotFound();
        $this->postJson("/api/inscriptions/{$i['id']}/annuler")->assertNotFound();
        $this->postJson('/api/inscriptions', ['depart_id' => $d['id'], 'client_id' => $clientB->id, 'lignes' => [['tarif_id' => $v['tarifs'][0]['id'], 'quantite' => 1]]])->assertStatus(422);
        $vb = $this->voyage();
        $db = $this->depart($vb);
        $this->postJson('/api/inscriptions', ['depart_id' => $db['id'], 'client_id' => $this->client->id, 'lignes' => [['tarif_id' => $vb['tarifs'][0]['id'], 'quantite' => 1]]])->assertStatus(422);
        $this->postJson('/api/depenses', ['date_depense' => now()->toDateString(), 'categorie' => 'autre', 'libelle' => 'x', 'montant' => 1, 'depart_id' => $d['id']])->assertStatus(422);
    }
}
