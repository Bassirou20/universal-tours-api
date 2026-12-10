<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\DemandeVisa;
use App\Models\Facture;
use App\Models\Notification;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Models\User;
use App\Support\FactureFilters;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Facture unique d'un dossier : un numéro et une ligne par achat pour le client ; dessous,
 * chaque achat garde son reste, si bien que les totaux ne comptent jamais deux fois.
 */
class FactureDossierTest extends TestCase
{
    private Agency $a;
    private User $owner;
    private User $agent;
    private Client $fatou;
    private Reservation $billet;
    private Reservation $hotel;
    private Reservation $devis;
    private DemandeVisa $visa;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $this->a = Agency::create(['name' => 'Facture dossier ' . $p, 'slug' => 'fdos-' . Str::lower(Str::random(8)), 'ref_prefix' => $p,
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $mk = fn (string $role) => User::create(['agency_id' => $this->a->id, 'nom' => 'N', 'prenom' => $role, 'role' => $role, 'actif' => true,
            'email' => 'fdos-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        $this->owner = $mk(User::ROLE_OWNER);
        $this->agent = $mk(User::ROLE_AGENT);

        Tenant::set($this->a->id, false);
        $this->fatou = Client::create(['agency_id' => $this->a->id, 'nom' => 'Sarr', 'prenom' => 'Fatou', 'telephone' => '770000001']);
        // Billet facturé, payé en partie
        $this->billet = $this->resa('billet_avion', Reservation::STATUT_CONFIRME, 375000);
        $this->billet->flightDetails()->create(['agency_id' => $this->a->id, 'ville_depart' => 'Dakar', 'ville_arrivee' => 'Paris', 'date_depart' => now()->addDays(20)->toDateString()]);
        $f = $this->facture(['reservation_id' => $this->billet->id], 375000);
        $f->paiements()->create(['agency_id' => $this->a->id, 'montant' => 200000, 'mode_paiement' => 'especes', 'date_paiement' => now()->toDateString(), 'statut' => 'recu']);
        // Hôtel confirmé, pas encore facturé
        $this->hotel = $this->resa('hotel', Reservation::STATUT_CONFIRME, 120000);
        // Devis : facture en brouillon
        $this->devis = $this->resa('hotel', Reservation::STATUT_EN_ATTENTE, 80000);
        $this->facture(['reservation_id' => $this->devis->id], 80000, 'brouillon');
        // Visa facturé, rien payé
        $this->visa = DemandeVisa::create(['agency_id' => $this->a->id, 'client_id' => $this->fatou->id, 'reference' => 'VIS-' . Str::random(5), 'pays_destination' => 'France',
            'statut' => DemandeVisa::STATUT_CONSTITUTION, 'montant_total' => 90000, 'date_voyage' => now()->addDays(20)->toDateString()]);
        $this->facture(['demande_visa_id' => $this->visa->id], 90000);
        Tenant::reset();
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function resa(string $type, string $statut, float $total): Reservation
    {
        return Reservation::create(['agency_id' => $this->a->id, 'client_id' => $this->fatou->id, 'type' => $type, 'statut' => $statut,
            'reference' => strtoupper(Str::random(8)), 'montant_total' => $total, 'montant_sous_total' => $total, 'montant_taxes' => 0]);
    }

    private function facture(array $achat, float $total, string $statut = 'emis'): Facture
    {
        return Facture::create($achat + ['agency_id' => $this->a->id, 'numero' => 'F-' . Str::random(6), 'date_facture' => now()->toDateString(),
            'montant_sous_total' => $total, 'montant_taxes' => 0, 'montant_total' => $total, 'statut' => $statut]);
    }

    private function dossier(array $elements): array
    {
        return $this->postJson('/api/dossiers', ['client_id' => $this->fatou->id, 'elements' => $elements])->assertCreated()->json();
    }

    private function f(int $id): Facture
    {
        return Facture::withoutGlobalScopes()->findOrFail($id);
    }

    private function paye(int $factureId): float
    {
        return round((float) Paiement::withoutGlobalScopes()->where('facture_id', $factureId)->where('statut', 'recu')->sum('montant'), 2);
    }

    private function resteGlobal(): float
    {
        Tenant::set($this->a->id, false);
        $r = (float) FactureFilters::dues(Facture::query())->selectRaw('coalesce(sum(' . FactureFilters::SQL_RESTE . '), 0) as r')->value('r');
        Tenant::reset();

        return round($r, 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_dossier_gets_one_invoice_and_a_payment_is_split_across_its_purchases(): void
    {
        $this->actingAs($this->agent, 'sanctum');
        $d = $this->dossier([['type' => 'reservation', 'id' => $this->billet->id], ['type' => 'reservation', 'id' => $this->hotel->id],
            ['type' => 'reservation', 'id' => $this->devis->id], ['type' => 'visa', 'id' => $this->visa->id]]);
        $this->assertNull($d['facture']);
        $this->assertSame(3, $d['a_regrouper'], 'Billet et visa facturés, et l\'hôtel confirmé, qui sera facturé au passage.');
        $resteAvant = $this->resteGlobal();

        $d = $this->postJson("/api/dossiers/{$d['id']}/facture")->assertCreated()->json();
        $g = $d['facture'];
        $this->assertMatchesRegularExpression('/^' . $this->a->ref_prefix . '-FAC-\d{6}-\d{3}$/', $g['numero']);
        $this->assertEquals(585000, $g['total'], 'Billet, hôtel (facturé au passage) et visa ; le devis reste à part.');
        $this->assertEquals(200000, $g['paye']);
        $this->assertEquals(385000, $g['reste']);
        $this->assertSame(3, $g['lignes']);
        $this->assertSame('partielle', $g['etat']);
        $this->assertEquals(585000, $d['totaux']['facture'], 'Les totaux du dossier ne changent pas.');
        $this->assertEquals(200000, $d['totaux']['paye']);
        $this->assertSame(0, $d['a_regrouper']);
        $this->postJson("/api/dossiers/{$d['id']}/facture")->assertStatus(422);

        // Pour le client et dans les listes : la seule facture du dossier, jamais ses lignes
        $lignes = Facture::withoutGlobalScopes()->where('groupe_id', $g['id'])->pluck('id')->all();
        $this->assertCount(3, $lignes);
        $liste = $this->getJson('/api/factures?per_page=50')->assertOk()->json();
        $ids = collect($liste['data'])->pluck('id')->all();
        $this->assertContains($g['id'], $ids);
        $this->assertEmpty(array_intersect($lignes, $ids), 'Les factures des achats regroupés ne sont plus listées.');
        $this->assertEquals(385000, $liste['totaux']['reste']);
        $this->assertSame($resteAvant + 120000.0, $this->resteGlobal(), 'Le reste de l\'agence ne compte qu\'une fois (plus l\'hôtel, facturé au passage).');
        $fiche = $this->getJson("/api/factures/{$g['id']}")->assertOk()->json();
        $this->assertSame('dossier', $fiche['dossier']['kind']);
        $this->assertSame('Fatou Sarr', $fiche['client']['nom']);
        $this->assertCount(3, $fiche['lignes']);
        $this->assertSame([$this->billet->reference, $this->visa->reference, $this->hotel->reference], array_column($fiche['lignes'], 'reference'));
        $enfant = $this->getJson("/api/factures/{$lignes[0]}")->assertOk()->json();
        $this->assertSame($g['numero'], $enfant['groupe']['numero']);
        $this->getJson("/api/factures/{$g['id']}/pdf")->assertOk();

        // Un paiement de 250 000 : 175 000 soldent le billet, 75 000 vont au visa
        $notifs = Notification::withoutGlobalScopes()->where('agency_id', $this->a->id)->max('id') ?? 0;
        $r = $this->postJson("/api/factures/{$g['id']}/paiements", ['montant' => 250000, 'mode_paiement' => 'wave', 'reference' => 'W-1'])->assertCreated()->json();
        $this->assertEquals(250000, $r['paiement']['montant']);
        $this->assertEquals(135000, $r['remaining']);
        $billetF = Facture::withoutGlobalScopes()->where('reservation_id', $this->billet->id)->sole();
        $visaF = Facture::withoutGlobalScopes()->where('demande_visa_id', $this->visa->id)->sole();
        $hotelF = Facture::withoutGlobalScopes()->where('reservation_id', $this->hotel->id)->sole();
        $this->assertEquals(375000, $this->paye($billetF->id));
        $this->assertSame('paye_totalement', $billetF->statut);
        $this->assertEquals(75000, $this->paye($visaF->id));
        $this->assertEquals(0, $this->paye($hotelF->id));
        $this->assertSame('paye_partiellement', $this->f($g['id'])->statut);
        $this->assertSame(2, Paiement::withoutGlobalScopes()->where('lot', Paiement::withoutGlobalScopes()->findOrFail($r['paiement']['id'])->lot)->count());
        $titres = Notification::withoutGlobalScopes()->where('agency_id', $this->a->id)->where('id', '>', $notifs)->where('type', 'payment_received')->pluck('title')->unique()->values()->all();
        $this->assertSame(['Paiement reçu, 250 000 XOF'], $titres, 'Une seule notification, pour le paiement entier.');

        // Le dossier, achat par achat, reste juste
        $d = $this->getJson("/api/dossiers/{$d['id']}")->assertOk()->json();
        $this->assertEquals(450000, $d['totaux']['paye']);
        $this->assertEquals(135000, $d['facture']['reste']);
        $this->assertEquals(0, collect($d['elements'])->firstWhere('id', $this->billet->id)['reste']);

        // La liste des paiements montre une ligne de 250 000 sur la facture du dossier
        $p = collect($this->getJson('/api/paiements?per_page=50')->assertOk()->json('data'))->where('reference', 'W-1')->values();
        $this->assertCount(1, $p);
        $this->assertEquals(250000, $p[0]['montant']);
        $this->assertSame($g['numero'], $p[0]['facture']['numero']);
        $this->getJson("/api/paiements/{$p[0]['id']}/recu")->assertOk();

        // Double clic : refusé ; jamais plus que le reste
        $deux = $this->postJson("/api/factures/{$g['id']}/paiements", ['montant' => 50000, 'mode_paiement' => 'wave', 'reference' => 'W-2'])->assertCreated()->json('paiement');
        $this->assertEquals(90000, $this->paye($visaF->id), '15 000 finissent le visa…');
        $this->assertEquals(35000, $this->paye($hotelF->id), '… et 35 000 vont à l\'hôtel.');
        $this->postJson("/api/factures/{$g['id']}/paiements", ['montant' => 50000, 'mode_paiement' => 'wave', 'reference' => 'W-2'])
            ->assertStatus(422)->assertJsonPath('code', 'paiement_identique');
        $this->postJson("/api/factures/{$g['id']}/paiements", ['montant' => 85001, 'mode_paiement' => 'especes'])->assertStatus(422)->assertJsonPath('code', 'trop_percu');

        // Le montant d'un paiement réparti ne se corrige pas ; son annulation porte sur tout le paiement
        $this->actingAs($this->owner, 'sanctum');
        $this->putJson("/api/paiements/{$p[0]['id']}", ['montant' => 200000])->assertStatus(422);
        $this->postJson("/api/paiements/{$p[0]['id']}/annuler", ['motif' => 'Erreur de saisie'])->assertOk();
        $this->postJson("/api/paiements/{$deux['id']}/annuler", ['motif' => 'Erreur de saisie'])->assertOk();
        $this->assertEquals(0, $this->paye($hotelF->id));
        $this->assertEquals(200000, $this->paye($billetF->id));
        $this->assertEquals(0, $this->paye($visaF->id));
        $this->assertSame('paye_partiellement', $this->f($g['id'])->statut);
        $this->assertEquals(385000, $this->getJson("/api/factures/{$g['id']}")->json('reste'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function purchases_join_and_leave_the_dossier_invoice_and_ungrouping_gives_each_its_invoice_back(): void
    {
        $this->actingAs($this->agent, 'sanctum');
        $d = $this->dossier([['type' => 'reservation', 'id' => $this->billet->id], ['type' => 'visa', 'id' => $this->visa->id]]);
        $g = $this->postJson("/api/dossiers/{$d['id']}/facture")->assertCreated()->json('facture');
        $this->assertEquals(465000, $g['total']);

        // Un achat ajouté au dossier rejoint sa facture
        $this->postJson("/api/dossiers/{$d['id']}/elements", ['elements' => [['type' => 'reservation', 'id' => $this->hotel->id]]])->assertOk();
        Tenant::set($this->a->id, false);
        $hotelF = $this->facture(['reservation_id' => $this->hotel->id], 120000);
        Tenant::reset();
        $this->assertSame($g['id'], $this->f($hotelF->id)->groupe_id, 'Facturé après coup, il rejoint la facture du dossier.');
        $this->assertEquals(585000, (float) $this->f($g['id'])->montant_total);

        // Un devis confirmé (sa facture émise) la rejoint aussi
        $this->postJson("/api/dossiers/{$d['id']}/elements", ['elements' => [['type' => 'reservation', 'id' => $this->devis->id]]])->assertOk();
        $devisF = Facture::withoutGlobalScopes()->where('reservation_id', $this->devis->id)->sole();
        $this->assertNull($devisF->groupe_id, 'Un brouillon ne rejoint pas la facture.');
        Tenant::set($this->a->id, false);
        $devisF->update(['statut' => 'emis']);
        Tenant::reset();
        $this->assertSame($g['id'], $this->f($devisF->id)->groupe_id);
        $this->assertEquals(665000, (float) $this->f($g['id'])->montant_total);

        // Le prix d'un achat change : la facture du dossier suit
        Tenant::set($this->a->id, false);
        $this->f($hotelF->id)->update(['montant_total' => 150000, 'montant_sous_total' => 150000]);
        Tenant::reset();
        $this->assertEquals(695000, (float) $this->f($g['id'])->montant_total);

        // Un achat retiré du dossier reprend sa facture
        $this->deleteJson("/api/dossiers/{$d['id']}/elements/visa/{$this->visa->id}")->assertOk();
        $visaF = Facture::withoutGlobalScopes()->where('demande_visa_id', $this->visa->id)->sole();
        $this->assertNull($visaF->groupe_id);
        $this->assertEquals(605000, (float) $this->f($g['id'])->montant_total);
        $this->assertContains($visaF->id, collect($this->getJson('/api/factures?per_page=50')->json('data'))->pluck('id')->all());

        // Pas de suppression du dossier tant qu'il a sa facture ; défaire : responsables seulement
        $this->deleteJson("/api/dossiers/{$d['id']}")->assertStatus(422);
        $this->deleteJson("/api/dossiers/{$d['id']}/facture")->assertForbidden();
        $this->actingAs($this->owner, 'sanctum');
        $d = $this->deleteJson("/api/dossiers/{$d['id']}/facture", ['motif' => 'Le client préfère une facture par achat'])->assertOk()->json();
        $this->assertNull($d['facture']);
        $this->assertSame('annule', $this->f($g['id'])->statut);
        $this->assertSame(0, Facture::withoutGlobalScopes()->where('groupe_id', $g['id'])->count());
        $ids = collect($this->getJson('/api/factures?per_page=50')->json('data'))->pluck('id')->all();
        $this->assertContains($hotelF->id, $ids);
        $this->assertContains($devisF->id, $ids);
        $this->assertEquals(200000, $this->paye(Facture::withoutGlobalScopes()->where('reservation_id', $this->billet->id)->sole()->id), 'Les paiements n\'ont pas bougé.');
        $this->deleteJson("/api/dossiers/{$d['id']}")->assertNoContent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_dossier_invoice_needs_two_billed_purchases_and_stays_in_its_agency(): void
    {
        $this->actingAs($this->agent, 'sanctum');
        $d = $this->dossier([['type' => 'visa', 'id' => $this->visa->id]]);
        $this->postJson("/api/dossiers/{$d['id']}/facture")->assertStatus(422);

        // Une autre agence ne voit ni le dossier ni la facture
        $this->postJson("/api/dossiers/{$d['id']}/elements", ['elements' => [['type' => 'reservation', 'id' => $this->billet->id]]])->assertOk();
        $g = $this->postJson("/api/dossiers/{$d['id']}/facture")->assertCreated()->json('facture');
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $b = Agency::create(['name' => 'Autre ' . $p, 'slug' => 'autre-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'plan' => Agency::PLAN_PRO,
            'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $autre = User::create(['agency_id' => $b->id, 'nom' => 'N', 'prenom' => 'X', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'autre-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        $this->actingAs($autre, 'sanctum');
        $this->getJson("/api/factures/{$g['id']}")->assertNotFound();
        $this->postJson("/api/dossiers/{$d['id']}/facture")->assertNotFound();
        $this->postJson("/api/factures/{$g['id']}/paiements", ['montant' => 1000, 'mode_paiement' => 'especes'])->assertNotFound();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_dossier_invoice_paid_with_the_client_avoir_lowers_it_and_a_cancel_gives_it_back(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $solde = fn () => (float) $this->getJson("/api/clients/{$this->fatou->id}/solde-avoir")->json('solde');
        $this->postJson('/api/avoirs', ['client_id' => $this->fatou->id, 'type' => 'depot', 'montant' => 300000])->assertCreated();
        $d = $this->dossier([['type' => 'reservation', 'id' => $this->billet->id], ['type' => 'visa', 'id' => $this->visa->id]]);
        $g = $this->postJson("/api/dossiers/{$d['id']}/facture")->assertCreated()->json('facture');
        $this->assertEquals(265000, $g['reste']);

        // Payé par avoir : réparti sur le billet et le visa, l'avoir baisse d'autant
        $p = $this->postJson("/api/factures/{$g['id']}/paiements", ['montant' => 250000, 'mode_paiement' => 'avoir'])->assertCreated()->json('paiement.id');
        $this->assertEquals(50000, $solde());
        $this->assertEquals(15000, $this->getJson("/api/factures/{$g['id']}")->json('reste'));
        // Jamais plus que l'avoir restant
        $this->postJson("/api/factures/{$g['id']}/paiements", ['montant' => 15000 + 50000, 'mode_paiement' => 'avoir'])->assertStatus(422);
        $this->assertEquals(50000, $solde());

        // Annulé : tout l'avoir revient au client
        $this->postJson("/api/paiements/{$p}/annuler", ['motif' => 'Erreur de saisie'])->assertOk();
        $this->assertEquals(300000, $solde());
        $this->assertEquals(265000, $this->getJson("/api/factures/{$g['id']}")->json('reste'));
    }
}
