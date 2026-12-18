<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\ClientAvoir;
use App\Models\DemandeVisa;
use App\Models\Facture;
use App\Models\Notification;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Models\User;
use App\Support\RecuPdf;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Un même versement réglé en plusieurs modes (avoir, espèces, carte, Wave…) : un paiement
 * par mode, tous ou aucun, une seule notification et un seul reçu.
 */
class PaiementPlusieursModesTest extends TestCase
{
    private Agency $a;
    private User $owner;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $this->a = Agency::create(['name' => 'Modes ' . $p, 'slug' => 'modes-' . Str::lower(Str::random(8)), 'ref_prefix' => $p,
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $this->owner = User::create(['agency_id' => $this->a->id, 'nom' => 'N', 'prenom' => 'Owner', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'modes-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        Tenant::set($this->a->id, false);
        $this->client = Client::create(['agency_id' => $this->a->id, 'nom' => 'Sarr', 'prenom' => 'Fatou', 'telephone' => '770000001']);
        ClientAvoir::create(['agency_id' => $this->a->id, 'client_id' => $this->client->id, 'type' => 'depot', 'montant' => 300000, 'solde_apres' => 300000,
            'reference' => 'AV-' . Str::random(6), 'date_avoir' => now()->toDateString()]);
        Tenant::reset();
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function resa(float $total, ?string $facture = 'emis'): Reservation
    {
        Tenant::set($this->a->id, false);
        $r = Reservation::create(['agency_id' => $this->a->id, 'client_id' => $this->client->id, 'type' => 'hotel', 'statut' => Reservation::STATUT_CONFIRME,
            'reference' => strtoupper(Str::random(8)), 'montant_total' => $total, 'montant_sous_total' => $total, 'montant_taxes' => 0]);
        if ($facture) {
            Facture::create(['agency_id' => $this->a->id, 'reservation_id' => $r->id, 'numero' => 'F-' . Str::random(6), 'date_facture' => now()->toDateString(),
                'montant_sous_total' => $total, 'montant_taxes' => 0, 'montant_total' => $total, 'statut' => $facture]);
        }
        Tenant::reset();

        return $r;
    }

    private function facture(string $colonne, int $id): Facture
    {
        return Facture::withoutGlobalScopes()->where($colonne, $id)->sole();
    }

    private function lignes(int $factureId)
    {
        return Paiement::withoutGlobalScopes()->where('facture_id', $factureId)->orderBy('id')->get();
    }

    private function avoir(): float
    {
        return (float) $this->getJson("/api/clients/{$this->client->id}/solde-avoir")->assertOk()->json('solde');
    }

    private function mode(string $mode, float $montant, array $plus = []): array
    {
        return ['mode_paiement' => $mode, 'montant' => $montant] + $plus;
    }

    #[Test]
    public function one_payment_can_be_made_with_credit_cash_card_and_mobile_money(): void
    {
        $f = $this->facture('reservation_id', $this->resa(1000000)->id);
        // L'auteur d'un paiement n'est pas prévenu : il faut un collègue
        $collegue = User::create(['agency_id' => $this->a->id, 'nom' => 'N', 'prenom' => 'Agent', 'role' => User::ROLE_AGENT, 'actif' => true,
            'email' => 'modes-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);

        $res = $this->postJson("/api/factures/{$f->id}/paiements", ['date_paiement' => now()->toDateString(), 'notes' => 'Solde du séjour', 'modes' => [
            $this->mode('avoir', 300000), $this->mode('especes', 250000), $this->mode('carte', 200000, ['reference' => 'CB-778']),
            $this->mode('wave', 150000), $this->mode('orange_money', 100000),
        ]])->assertCreated()->assertJsonPath('remaining', 0)->assertJsonPath('facture.statut', 'paye_totalement');
        $this->assertEquals(1000000, $res->json('paiement.montant'));

        $l = $this->lignes($f->id);
        $this->assertSame(['avoir', 'especes', 'carte', 'wave', 'orange_money'], $l->pluck('mode_paiement')->all());
        $this->assertSame(1, $l->pluck('versement')->filter()->unique()->count());
        $this->assertSame('CB-778', $l[2]->reference);
        $this->assertSame(['Solde du séjour'], $l->pluck('notes')->unique()->all());
        $this->assertSame(0.0, $this->avoir());

        // L'équipe : « Paiement reçu » pour le total, puis « Facture soldée », pas une alerte par mode
        $n = Notification::withoutGlobalScopes()->where('user_id', $collegue->id)->orderBy('id')->get();
        $this->assertSame(['payment_received', 'invoice_paid'], $n->pluck('type')->all());
        $this->assertStringContainsString('1 000 000', $n[0]->title);
        $this->assertStringContainsString('Avoir client + Espèces + Carte + Wave + Orange Money', $n[0]->body);

        // Les totaux par mode restent justes
        $parMode = collect($this->getJson('/api/paiements')->assertOk()->json('par_mode'))->pluck('total', 'mode');
        $this->assertEquals(300000, $parMode['avoir']);
        $this->assertEquals(150000, $parMode['wave']);
    }

    #[Test]
    public function the_receipt_shows_the_whole_payment_and_each_mode(): void
    {
        $r = $this->resa(1000000);
        $f = $this->facture('reservation_id', $r->id);
        $this->postJson("/api/factures/{$f->id}/paiements", ['modes' => [$this->mode('especes', 250000), $this->mode('carte', 200000, ['reference' => 'CB-778'])]])->assertCreated();
        $l = $this->lignes($f->id);

        // Dans la liste : une ligne par mode, chacune avec le total du versement
        foreach ($this->getJson("/api/paiements?facture_id={$f->id}")->assertOk()->assertJsonCount(2, 'data')->json('data') as $vu) {
            $this->assertEquals([450000, 2], [$vu['versement_total'], $vu['versement_modes']]);
        }

        // Le même reçu, quel que soit le mode depuis lequel on l'ouvre
        Tenant::set($this->a->id, false);
        foreach ($l as $p) {
            [$vue, , $modes] = \App\Http\Controllers\API\PaiementController::pourRecu(Paiement::findOrFail($p->id));
            $this->assertSame($l[0]->id, $vue->id);
            $this->assertEquals(450000, $vue->montant);
            $this->assertSame([['mode' => 'especes', 'montant' => 250000.0, 'reference' => null], ['mode' => 'carte', 'montant' => 200000.0, 'reference' => 'CB-778']], $modes);
        }
        $recu = RecuPdf::donneesPaiement($vue, $f, $modes, ['total' => 1000000.0, 'paye' => 450000.0, 'reste' => 550000.0]);
        $html = view('pdf.recu', $vars = RecuPdf::variables($this->a, $recu))->render();
        Tenant::reset();
        $texte = html_entity_decode(preg_replace('/\s+/', ' ', strip_tags(preg_replace('#<style.*?</style>#s', '', str_replace('<', ' <', $html)))), ENT_QUOTES);
        foreach (['AVIS DE RECETTE', '# 450.000 #', 'Quatre cent cinquante mille francs CFA', 'Reçu de : Fatou Sarr', 'En règlement de : Acompte, ', 'Espèces Carte bancaire 250.000 200.000 CB-778',
            'Owner N', '450.000 550.000 1.000.000', $f->numero, $r->reference] as $attendu) {
            $this->assertStringContainsString($attendu, $texte);
        }
        // Pas de cachet enregistré : un cachet rond au nom de l'agence
        $this->assertStringStartsWith('data:image/png;base64,', (string) $vars['cachet']);
        $this->assertStringContainsString($vars['cachet'], $html);
        $this->get("/api/paiements/{$l[1]->id}/recu")->assertOk()->assertHeader('content-type', 'application/pdf');

        // Sur son lien de suivi, le client voit un seul versement
        $token = $this->postJson("/api/dossiers/reservation/{$r->id}/suivi/lien", ['nouveau' => false])->assertCreated()->json('lien.token');
        $suivi = $this->getJson("/api/suivi/{$token}")->assertOk()->assertJsonCount(1, 'paiements')->assertJsonPath('paiements.0.mode', 'Espèces, Carte bancaire');
        $this->assertEquals(450000, $suivi->json('paiements.0.montant'));
        $this->get("/api/suivi/{$token}/paiements/{$suivi->json('paiements.0.id')}/recu")->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    #[Test]
    public function a_refused_mode_cancels_the_whole_payment(): void
    {
        $f = $this->facture('reservation_id', $this->resa(1000000)->id);
        $url = "/api/factures/{$f->id}/paiements";

        // L'avoir ne suffit pas : les espèces ne sont pas gardées seules
        $this->postJson($url, ['modes' => [$this->mode('especes', 200000), $this->mode('avoir', 400000)]])->assertStatus(422);
        // Plus que le reste à payer, même si chaque mode passe seul
        $this->postJson($url, ['modes' => [$this->mode('especes', 600000), $this->mode('wave', 500000)]])->assertStatus(422)->assertJsonPath('code', 'trop_percu')->assertJsonPath('reste', 1000000);
        $this->postJson($url, ['modes' => [$this->mode('especes', 600000), $this->mode('virement', 500000, ['statut' => 'en_attente'])]])->assertStatus(422)->assertJsonPath('code', 'trop_percu');
        // Un montant manquant, un mode inconnu, ou deux façons de dire le montant
        $this->postJson($url, ['modes' => [$this->mode('especes', 0)]])->assertStatus(422);
        $this->postJson($url, ['modes' => [$this->mode('troc', 1000)]])->assertStatus(422);
        $this->postJson($url, ['montant' => 5000, 'mode_paiement' => 'especes', 'modes' => [$this->mode('wave', 5000)]])->assertStatus(422);
        $this->postJson($url, [])->assertStatus(422)->assertJsonPath('errors.montant.0', 'Indiquez le montant.');

        $this->assertCount(0, $this->lignes($f->id));
        $this->assertSame(300000.0, $this->avoir());
        $this->assertSame('emis', $f->fresh()->statut);

        // Double clic : un seul versement
        $corps = ['modes' => [$this->mode('especes', 100000), $this->mode('wave', 50000)]];
        $this->postJson($url, $corps)->assertCreated();
        $this->postJson($url, $corps)->assertStatus(422)->assertJsonPath('code', 'paiement_identique');
        $this->assertCount(2, $this->lignes($f->id));
    }

    #[Test]
    public function each_mode_can_wait_or_be_cancelled_on_its_own(): void
    {
        $f = $this->facture('reservation_id', $this->resa(1000000)->id);
        $res = $this->postJson("/api/factures/{$f->id}/paiements", ['modes' => [
            $this->mode('cheque', 500000, ['statut' => 'en_attente', 'reference' => 'CHQ-12']), $this->mode('avoir', 300000, ['statut' => 'en_attente']), $this->mode('especes', 200000),
        ]])->assertCreated();
        // Le chèque n'est pas encore arrivé : reçu de 500 000, reste 500 000
        $this->assertEquals(500000, $res->json('paiement.montant'));
        $this->assertEquals(500000, $res->json('remaining'));
        [$cheque, $avoir] = $this->lignes($f->id);
        $this->assertSame(['en_attente', 'recu'], [$cheque->statut, $avoir->statut]);

        $this->putJson("/api/paiements/{$cheque->id}", ['statut' => 'recu'])->assertOk();
        $this->assertSame('paye_totalement', $f->fresh()->statut);

        // Annuler la part payée par avoir : l'avoir revient, les autres modes restent
        $this->postJson("/api/paiements/{$avoir->id}/annuler", ['motif' => 'Le client garde son avoir'])->assertOk();
        $this->assertSame(300000.0, $this->avoir());
        $this->assertSame('paye_partiellement', $f->fresh()->statut);
        $this->assertSame(['recu', 'annule', 'recu'], $this->lignes($f->id)->pluck('statut')->all());
    }

    #[Test]
    public function reservations_visas_dossiers_and_travel_registrations_accept_several_modes(): void
    {
        $modes = ['modes' => [$this->mode('avoir', 50000), $this->mode('especes', 30000), $this->mode('wave', 20000)]];

        // Réservation sans facture : l'acompte crée la facture
        $r = $this->resa(200000, null);
        $this->postJson("/api/reservations/{$r->id}/encaisser", $modes)->assertCreated();
        $this->assertCount(3, $this->lignes($this->facture('reservation_id', $r->id)->id));

        Tenant::set($this->a->id, false);
        $v = DemandeVisa::create(['agency_id' => $this->a->id, 'client_id' => $this->client->id, 'reference' => 'VIS-' . Str::random(5), 'pays_destination' => 'France',
            'statut' => DemandeVisa::STATUT_CONSTITUTION, 'montant_total' => 100000]);
        Tenant::reset();
        $this->postJson("/api/demandes-visa/{$v->id}/encaisser", $modes)->assertCreated();
        $this->assertSame('paye_totalement', $this->facture('demande_visa_id', $v->id)->statut);

        // Facture d'un dossier : chaque mode se répartit sur les achats, un seul versement
        $r1 = $this->resa(60000);
        $r2 = $this->resa(40000);
        $d = $this->postJson('/api/dossiers', ['client_id' => $this->client->id, 'elements' => [['type' => 'reservation', 'id' => $r1->id], ['type' => 'reservation', 'id' => $r2->id]]])->assertCreated()->json();
        $g = Facture::withoutGlobalScopes()->where('dossier_id', $d['id'])->whereNull('groupe_id')->first();
        if (! $g) {
            $this->postJson("/api/dossiers/{$d['id']}/facture")->assertSuccessful();
            $g = Facture::withoutGlobalScopes()->where('dossier_id', $d['id'])->whereNull('groupe_id')->firstOrFail();
        }
        $res = $this->postJson("/api/factures/{$g->id}/paiements", $modes)->assertCreated();
        $this->assertEquals(100000, $res->json('paiement.montant'));
        $this->assertEquals(0, $res->json('remaining'));
        $this->assertSame('paye_totalement', $g->fresh()->statut);

        // Voyage : acompte à l'inscription, puis le solde
        $voyage = $this->postJson('/api/voyages', ['categorie' => 'Excursion', 'nom' => 'Îles du Saloum', 'tarifs' => [['libelle' => 'Adulte', 'prix' => 150000, 'personnes' => 1]]])->assertCreated()->json();
        $depart = $this->postJson("/api/voyages/{$voyage['id']}/departs", ['date_depart' => now()->addDays(20)->toDateString(), 'places' => 5])->assertCreated()->json();
        $i = $this->postJson('/api/inscriptions', ['depart_id' => $depart['id'], 'client_id' => $this->client->id, 'lignes' => [['tarif_id' => $depart['tarifs'][0]['id'], 'quantite' => 1]],
            'acompte' => $modes])->assertCreated();
        $this->assertEquals(50000, $i->json('reste'));
        $url = "/api/inscriptions/{$i->json('id')}/encaisser";
        $this->postJson($url, ['modes' => [$this->mode('especes', 40000), $this->mode('carte', 20000)]])->assertStatus(422);
        $this->assertEquals(0, $this->postJson($url, ['modes' => [$this->mode('especes', 40000), $this->mode('carte', 10000)]])->assertCreated()->json('reste'));
        $this->assertSame(100000.0, $this->avoir());
    }

    #[Test]
    public function a_single_mode_stays_a_simple_payment(): void
    {
        $f = $this->facture('reservation_id', $this->resa(100000)->id);
        $this->postJson("/api/factures/{$f->id}/paiements", ['montant' => 40000, 'mode_paiement' => 'especes'])->assertCreated();
        $this->postJson("/api/factures/{$f->id}/paiements", ['modes' => [$this->mode('wave', 60000)]])->assertCreated();
        $this->assertSame([null, null], $this->lignes($f->id)->pluck('versement')->all());
        $this->assertSame('paye_totalement', $f->fresh()->statut);
    }
}
