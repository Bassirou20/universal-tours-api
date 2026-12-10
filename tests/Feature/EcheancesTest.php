<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\FactureEcheance;
use App\Models\Reservation;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Paiement en plusieurs fois : le plan du départ arrive tout seul sur la facture de chaque
 * inscription, l'agent l'ajuste, l'état de chaque échéance suit l'argent reçu, et les
 * échéances proches ou passées apparaissent dans les rappels de l'agence.
 */
class EcheancesTest extends TestCase
{
    private Agency $a;
    private User $owner;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $this->a = Agency::create(['name' => 'Echeances ' . $p, 'slug' => 'ech-' . Str::lower(Str::random(8)), 'ref_prefix' => $p,
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $this->owner = User::create(['agency_id' => $this->a->id, 'nom' => 'N', 'prenom' => 'Awa', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'ech-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        Tenant::set($this->a->id, false);
        $this->client = Client::create(['agency_id' => $this->a->id, 'nom' => 'Diop', 'prenom' => 'Moussa', 'telephone' => '770000002']);
        Tenant::reset();
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function depart(array $plan, int $dans = 60): array
    {
        $v = $this->postJson('/api/voyages', ['categorie' => 'Oumrah', 'nom' => 'Oumrah Ramadan', 'tarifs' => [['libelle' => 'Adulte', 'prix' => 2500000, 'personnes' => 1]]])
            ->assertCreated()->json();

        return $this->postJson("/api/voyages/{$v['id']}/departs", ['date_depart' => now()->addDays($dans)->toDateString(), 'places' => 40, 'plan_paiement' => $plan])
            ->assertCreated()->json();
    }

    private function inscrire(array $d, int $adultes = 1): int
    {
        return $this->postJson('/api/inscriptions', ['depart_id' => $d['id'], 'client_id' => $this->client->id,
            'lignes' => [['tarif_id' => $d['tarifs'][0]['id'], 'quantite' => $adultes]]])->assertCreated()->json('id');
    }

    private function factureDe(int $inscriptionId): Facture
    {
        return Facture::withoutGlobalScopes()->where('inscription_id', $inscriptionId)->sole();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_departure_plan_lands_on_each_inscription_and_follows_the_money(): void
    {
        // Un plan qui ne fait pas 100 % est refusé
        $v = $this->postJson('/api/voyages', ['categorie' => 'Hajj', 'nom' => 'Hajj', 'tarifs' => [['libelle' => 'Adulte', 'prix' => 10, 'personnes' => 1]]])->json();
        $this->postJson("/api/voyages/{$v['id']}/departs", ['date_depart' => now()->addDays(90)->toDateString(),
            'plan_paiement' => [['pourcentage' => 30, 'quand' => 'inscription'], ['pourcentage' => 60, 'quand' => 'avant_depart', 'jours' => 30]]])
            ->assertStatus(422)->assertJsonValidationErrors('plan_paiement');

        $d = $this->depart([
            ['pourcentage' => 40, 'quand' => 'avant_depart', 'jours' => 20],
            ['pourcentage' => 30, 'quand' => 'inscription'],
            ['pourcentage' => 30, 'quand' => 'avant_depart', 'jours' => 45],
        ]);
        $this->assertSame([30.0, 30.0, 40.0], array_map('floatval', array_column($d['plan_paiement'], 'pourcentage')), 'Rangé : l\'inscription, puis du plus loin au plus près du départ.');

        $id = $this->inscrire($d);
        $f = $this->factureDe($id);
        $fiche = $this->getJson("/api/factures/{$f->id}")->assertOk()->json();
        $this->assertSame([750000.0, 750000.0, 1000000.0], array_map('floatval', array_column($fiche['echeances'], 'montant')));
        $this->assertSame([now()->toDateString(), now()->addDays(15)->toDateString(), now()->addDays(40)->toDateString()], array_column($fiche['echeances'], 'date'));
        $this->assertSame(["Acompte à l'inscription", 'Versement 2', 'Solde'], array_column($fiche['echeances'], 'libelle'));
        $this->assertSame(['a_venir', 'a_venir', 'a_venir'], array_column($fiche['echeances'], 'etat'));
        $this->assertSame(now()->toDateString(), $this->factureDe($id)->due_date->toDateString(), 'L\'échéance de la facture suit la prochaine échéance.');

        // 900 000 reçus : l'acompte est payé, le versement 2 l'est en partie
        $this->postJson("/api/factures/{$f->id}/paiements", ['montant' => 900000, 'mode_paiement' => 'wave'])->assertCreated();
        $e = $this->getJson("/api/factures/{$f->id}")->json('echeances');
        $this->assertSame(['payee', 'partielle', 'a_venir'], array_column($e, 'etat'));
        $this->assertEquals(600000, $e[1]['reste']);
        $this->assertSame(now()->addDays(15)->toDateString(), $this->factureDe($id)->due_date->toDateString());
        $this->assertSame(1, $this->getJson("/api/factures/{$f->id}")->json('echeancier.payees'));

        // Une place de plus : le solde absorbe la différence
        $this->putJson("/api/inscriptions/{$id}", ['lignes' => [['tarif_id' => $d['tarifs'][0]['id'], 'quantite' => 2]]])->assertOk();
        $e = $this->getJson("/api/factures/{$f->id}")->json('echeances');
        $this->assertSame([750000.0, 750000.0, 3500000.0], array_map('floatval', array_column($e, 'montant')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_agent_adjusts_the_plan_and_late_instalments_show_in_the_reminders(): void
    {
        $d = $this->depart([['pourcentage' => 50, 'quand' => 'inscription'], ['pourcentage' => 50, 'quand' => 'avant_depart', 'jours' => 30]]);
        $f = $this->factureDe($this->inscrire($d));

        // Le total doit tomber juste
        $this->putJson("/api/factures/{$f->id}/echeances", ['echeances' => [
            ['date' => now()->subDays(3)->toDateString(), 'montant' => 1000000, 'libelle' => 'Acompte'],
            ['date' => now()->addDays(10)->toDateString(), 'montant' => 1000000],
        ]])->assertStatus(422)->assertJsonValidationErrors('echeances');
        $fiche = $this->putJson("/api/factures/{$f->id}/echeances", ['echeances' => [
            ['date' => now()->addDays(10)->toDateString(), 'montant' => 1000000],
            ['date' => now()->subDays(3)->toDateString(), 'montant' => 1000000, 'libelle' => 'Acompte'],
            ['date' => now()->addDays(40)->toDateString(), 'montant' => 500000, 'libelle' => 'Solde'],
        ]])->assertOk()->json();
        $this->assertSame(['Acompte', null, 'Solde'], array_column($fiche['echeances'], 'libelle'), 'Remises dans l\'ordre des dates.');
        $this->assertSame(['en_retard', 'a_venir', 'a_venir'], array_column($fiche['echeances'], 'etat'));
        $this->assertSame(3, $fiche['echeances'][0]['retard']);
        $this->assertSame(1, $fiche['echeancier']['en_retard']['nombre']);

        // Dans les rappels : en retard, et compté dans les urgents
        $r = $this->getJson('/api/rappels')->assertOk()->json();
        $item = collect($r['rappels']['echeances'])->firstWhere('facture_id', $f->id);
        $this->assertNotNull($item);
        $this->assertTrue($item['en_retard']);
        $this->assertEquals(1000000, $item['montant'], 'L\'acompte passé ; le versement dans 10 jours n\'est pas encore à relancer.');
        $this->assertGreaterThanOrEqual(1, $r['urgents']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function grouping_moves_the_instalments_to_the_dossier_invoice_and_back(): void
    {
        $d = $this->depart([['pourcentage' => 30, 'quand' => 'inscription'], ['pourcentage' => 70, 'quand' => 'avant_depart', 'jours' => 30]]);
        $ins = $this->inscrire($d);
        $f = $this->factureDe($ins);
        Tenant::set($this->a->id, false);
        $billet = Reservation::create(['agency_id' => $this->a->id, 'client_id' => $this->client->id, 'type' => 'billet_avion', 'statut' => Reservation::STATUT_CONFIRME,
            'reference' => strtoupper(Str::random(8)), 'montant_total' => 500000, 'montant_sous_total' => 500000, 'montant_taxes' => 0]);
        $fb = Facture::create(['agency_id' => $this->a->id, 'reservation_id' => $billet->id, 'numero' => 'F-' . Str::random(6), 'date_facture' => now()->toDateString(),
            'montant_sous_total' => 500000, 'montant_taxes' => 0, 'montant_total' => 500000, 'statut' => 'emis']);
        Tenant::reset();

        $dos = $this->postJson('/api/dossiers', ['client_id' => $this->client->id, 'elements' => [['type' => 'inscription', 'id' => $ins], ['type' => 'reservation', 'id' => $billet->id]]])->json();
        $g = $this->postJson("/api/dossiers/{$dos['id']}/facture")->assertCreated()->json('facture');
        $this->assertEquals(3000000, $g['total']);
        $e = $this->getJson("/api/factures/{$g['id']}")->json('echeances');
        $this->assertSame([750000.0, 2250000.0], array_map('floatval', array_column($e, 'montant')), 'Le plan du voyage passe sur la facture du dossier ; le solde absorbe le billet.');
        $this->assertSame(0, FactureEcheance::withoutGlobalScopes()->where('facture_id', $f->id)->count());
        $this->putJson("/api/factures/{$f->id}/echeances", ['echeances' => []])->assertStatus(422);

        $this->deleteJson("/api/dossiers/{$dos['id']}/facture")->assertOk();
        $e = $this->getJson("/api/factures/{$f->id}")->json('echeances');
        $this->assertSame([750000.0, 1750000.0], array_map('floatval', array_column($e, 'montant')), 'Défaite, l\'inscription retrouve son plan, à son montant.');
        $this->assertSame([], $this->getJson("/api/factures/{$fb->id}")->json('echeances'));
    }
}
