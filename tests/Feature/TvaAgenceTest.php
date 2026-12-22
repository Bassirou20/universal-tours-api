<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\ClientAvoir;
use App\Models\DemandeVisa;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Models\User;
use App\Services\VentesDuMois;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * TVA au choix de l'agence : désactivée par défaut, elle porte sur les frais de l'agence et
 * s'ajoute au prix hors taxe. Son taux est figé sur chaque vente. Et l'avoir d'un client sert
 * aussi à payer l'acompte d'une réservation qu'on vient de créer.
 */
class TvaAgenceTest extends TestCase
{
    private Agency $a;
    private User $owner;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $this->a = Agency::create(['name' => 'Tva ' . $p, 'slug' => 'tva-' . Str::lower(Str::random(8)), 'ref_prefix' => $p,
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $this->owner = User::create(['agency_id' => $this->a->id, 'nom' => 'N', 'prenom' => 'Awa', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'tva-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        Tenant::set($this->a->id, false);
        $this->client = Client::create(['agency_id' => $this->a->id, 'nom' => 'Sow', 'prenom' => 'Fatou', 'telephone' => '770000009']);
        Tenant::reset();
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function billet(float $achat, float $frais): array
    {
        return $this->postJson('/api/reservations', [
            'type' => 'billet_avion', 'client_id' => $this->client->id, 'passenger_is_client' => true, 'nombre_personnes' => 1,
            'montant_sous_total' => $achat, 'montant_taxes' => $frais, 'montant_total' => $achat + $frais,
        ])->assertCreated()->json();
    }

    private function facture(int $reservationId): Facture
    {
        return Facture::withoutGlobalScopes()->where('reservation_id', $reservationId)->where('nature', Facture::DOSSIER)->sole();
    }

    private function resa(int $id): Reservation
    {
        return Reservation::withoutGlobalScopes()->findOrFail($id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function without_the_setting_nothing_changes(): void
    {
        $this->getJson('/api/agency/me')->assertJsonPath('tva_active', false)->assertJsonPath('tva_taux', 18);
        $r = $this->billet(300000, 20000);
        $this->assertEquals(320000, (float) $this->resa($r['id'])->montant_total);
        $this->assertEquals(0, (float) $this->resa($r['id'])->montant_tva);
        $this->assertNull($this->resa($r['id'])->tva_taux);
        $this->assertEquals(320000, (float) $this->facture($r['id'])->montant_total);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function vat_on_the_fees_is_added_and_each_sale_keeps_its_rate(): void
    {
        $this->patchJson('/api/agency/me', ['tva_taux' => 75])->assertStatus(422)->assertJsonValidationErrors('tva_taux');
        $this->patchJson('/api/agency/me', ['tva_active' => true, 'tva_taux' => 18])->assertOk();

        // Billet : 300 000 d'achat, 20 000 de frais, TVA 18 % des frais = 3 600
        $r = $this->billet(300000, 20000);
        $resa = $this->resa($r['id']);
        $this->assertEquals(18, $resa->tva_taux);
        $this->assertEquals(3600, (float) $resa->montant_tva);
        $this->assertEquals(323600, (float) $resa->montant_total);
        $this->assertEquals(300000, (float) $resa->montant_sous_total);
        $f = $this->facture($r['id']);
        $this->assertEquals(323600, (float) $f->montant_total);
        $this->assertEquals(3600, (float) $f->montant_tva);
        $this->assertEquals(18, $f->tva_taux);
        $this->getJson("/api/factures/{$f->id}")->assertJsonPath('reste', 323600);

        // Le prix change : la TVA et la facture suivent
        $this->patchJson("/api/reservations/{$r['id']}", ['montant_sous_total' => 300000, 'montant_taxes' => 30000, 'montant_total' => 330000])->assertOk();
        $this->assertEquals(5400, (float) $this->resa($r['id'])->montant_tva);
        $this->assertEquals(335400, (float) $this->resa($r['id'])->montant_total);
        $this->assertEquals(335400, (float) $this->facture($r['id'])->fresh()->montant_total);

        // Un nouveau taux ne touche pas les ventes déjà faites
        $this->patchJson('/api/agency/me', ['tva_taux' => 10])->assertOk();
        $this->patchJson("/api/reservations/{$r['id']}", ['notes' => 'Siège hublot'])->assertOk();
        $this->assertEquals(335400, (float) $this->resa($r['id'])->montant_total);
        $autre = $this->billet(100000, 10000);
        $this->assertEquals(111000, (float) $this->resa($autre['id'])->montant_total);

        // Sans frais (hôtel au seul prix de vente) : pas de TVA
        $hotel = $this->postJson('/api/reservations', ['type' => 'hotel', 'client_id' => $this->client->id, 'nombre_personnes' => 1, 'montant_total' => 250000,
            'hotel_details' => ['etablissement' => 'Hôtel Teranga', 'date_arrivee' => now()->addDays(10)->toDateString(), 'date_depart' => now()->addDays(12)->toDateString()]])
            ->assertCreated()->json();
        $this->assertEquals(250000, (float) $this->resa($hotel['id'])->montant_total);
        $this->assertEquals(0, (float) $this->resa($hotel['id'])->montant_tva);

        // TVA retirée : les nouvelles ventes n'en ont plus, les anciennes la gardent
        $this->patchJson('/api/agency/me', ['tva_active' => false])->assertOk();
        $sans = $this->billet(100000, 10000);
        $this->assertEquals(110000, (float) $this->resa($sans['id'])->montant_total);
        $this->assertEquals(335400, (float) $this->resa($r['id'])->montant_total);

        // L'état des ventes porte la TVA (hors marge)
        Tenant::set($this->a->id, false);
        $ligne = VentesDuMois::lignes(now()->startOfMonth(), now()->endOfMonth())->firstWhere('numero', $r['reference']);
        Tenant::reset();
        $this->assertEquals(5400, $ligne['tva']);
        $this->assertEquals(30000, $ligne['frais']);
        $this->assertEquals(335400, $ligne['total']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_visa_carries_vat_on_its_service_fees_and_the_pdf_shows_it(): void
    {
        $this->patchJson('/api/agency/me', ['tva_active' => true, 'tva_taux' => 18])->assertOk();
        $d = $this->postJson('/api/demandes-visa', [
            'client_id' => $this->client->id, 'pays_destination' => 'France', 'frais_consulaires' => 50000, 'frais_service' => 20000,
            'demandeurs' => [['prenom' => 'Fatou', 'nom' => 'Sow'], ['prenom' => 'Ali', 'nom' => 'Sow']],
        ])->assertCreated()->json();
        $v = DemandeVisa::withoutGlobalScopes()->findOrFail($d['id']);
        $this->assertEquals(7200, $v->montant_tva);
        $this->assertEquals(147200, $v->montant_total);

        $this->postJson("/api/demandes-visa/{$d['id']}/encaisser", ['montant' => 10000, 'mode_paiement' => 'especes'])->assertCreated();
        $f = Facture::withoutGlobalScopes()->where('demande_visa_id', $d['id'])->sole();
        $this->assertEquals(147200, (float) $f->montant_total);
        $this->assertEquals(7200, (float) $f->montant_tva);
        $this->assertEquals(40000, (float) $f->montant_taxes);
        $this->assertEquals(100000, (float) $f->montant_sous_total);

        Tenant::set($this->a->id, false);
        $controleur = app(\App\Http\Controllers\API\FactureController::class);
        $html = (function (Facture $f) {
            $f->load(self::DETAIL);

            return view('pdf.facture', ['facture' => $f, 'pay' => $this->payMeta($f), 'logoPath' => null, 'agency' => Agency::find($f->agency_id),
                'lignesDossier' => null, 'echeances' => []])->render();
        })->call($controleur, $f->fresh());
        Tenant::reset();
        foreach (['Total hors TVA', '140 000', 'TVA 18 % sur les frais de service', '7 200', 'Total TTC', '147 200'] as $attendu) {
            $this->assertStringContainsString($attendu, $html);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_vat_of_each_sale_is_owed_to_the_treasury(): void
    {
        $this->patchJson('/api/agency/me', ['tva_active' => true, 'tva_taux' => 18])->assertOk();
        $tva = fn () => \App\Models\Depense::withoutGlobalScopes()->where('agency_id', $this->a->id)->where('source', 'tva');

        // Billet : TVA 18 % de 20 000 de frais = 3 600, à régler au Trésor public (créé au besoin)
        $r = $this->billet(300000, 20000);
        $dep = $tva()->where('reservation_id', $r['id'])->sole();
        $this->assertEquals(3600, (float) $dep->montant);
        $this->assertSame(['tva', 'en_attente', 'Trésor public'], [$dep->categorie, $dep->statut, $dep->fournisseur_nom]);
        $this->assertSame('impots', \App\Models\Fournisseur::withoutGlobalScopes()->where('agency_id', $this->a->id)->where('nom', 'Trésor public')->value('type'));

        // Le prix change : la TVA suit. Elle ne s'efface pas à la main ; déclarée, elle passe « payée »
        $this->patchJson("/api/reservations/{$r['id']}", ['montant_sous_total' => 300000, 'montant_taxes' => 30000, 'montant_total' => 330000])->assertOk();
        $this->assertEquals(5400, (float) $dep->fresh()->montant);
        $this->deleteJson("/api/depenses/{$dep->id}")->assertStatus(422);
        $this->putJson("/api/depenses/{$dep->id}", ['statut' => 'paye', 'montant' => 1])->assertOk();
        $this->assertSame(['paye', 5400.0], [$dep->fresh()->statut, (float) $dep->fresh()->montant]);

        // Un devis ne doit rien ; une vente annulée retire sa TVA pas encore payée
        $devis = $this->postJson('/api/reservations', ['type' => 'billet_avion', 'client_id' => $this->client->id, 'passenger_is_client' => true, 'as_devis' => true,
            'nombre_personnes' => 1, 'montant_sous_total' => 100000, 'montant_taxes' => 10000, 'montant_total' => 110000])->assertCreated()->json();
        $this->assertSame(0, $tva()->where('reservation_id', $devis['id'])->count());
        $r2 = $this->billet(100000, 10000);
        $this->assertSame(1, $tva()->where('reservation_id', $r2['id'])->count());
        $this->postJson("/api/reservations/{$r2['id']}/annuler")->assertOk();
        $this->assertSame(0, $tva()->where('reservation_id', $r2['id'])->count());

        // Visa : TVA sur les frais de service
        $d = $this->postJson('/api/demandes-visa', ['client_id' => $this->client->id, 'pays_destination' => 'France', 'frais_consulaires' => 50000, 'frais_service' => 20000,
            'demandeurs' => [['prenom' => 'Fatou', 'nom' => 'Sow']]])->assertCreated()->json();
        $this->assertEquals(3600, (float) $tva()->where('demande_visa_id', $d['id'])->value('montant'));

        // Un autre fournisseur choisi par l'agence
        $dgid = $this->postJson('/api/fournisseurs', ['nom' => 'DGID', 'type' => 'impots'])->assertCreated()->json('fournisseur.id');
        $this->patchJson('/api/agency/me', ['tva_fournisseur_id' => $dgid])->assertOk();
        $r3 = $this->billet(100000, 10000);
        $this->assertSame('DGID', $tva()->where('reservation_id', $r3['id'])->value('fournisseur_nom'));

        // La reprise de l'historique ne double rien
        \App\Services\TvaDepenseService::syncAll($this->a->id);
        $this->assertSame(3, $tva()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_deposit_pays_the_down_payment_of_a_new_reservation(): void
    {
        $this->postJson('/api/avoirs', ['client_id' => $this->client->id, 'type' => 'depot', 'montant' => 100000])->assertCreated();
        $r = $this->billet(250000, 15000);

        // Plus que le dépôt : refusé, rien n'est enregistré
        $this->postJson("/api/reservations/{$r['id']}/encaisser", ['montant' => 150000, 'mode_paiement' => 'avoir'])->assertStatus(422);
        $this->assertSame(0, Paiement::withoutGlobalScopes()->where('facture_id', $this->facture($r['id'])->id)->count());

        $this->postJson("/api/reservations/{$r['id']}/encaisser", ['montant' => 60000, 'mode_paiement' => 'avoir'])->assertSuccessful();
        $p = Paiement::withoutGlobalScopes()->where('facture_id', $this->facture($r['id'])->id)->sole();
        $this->assertSame(Paiement::MODE_AVOIR, $p->mode_paiement);
        $this->getJson("/api/clients/{$this->client->id}/solde-avoir")->assertJsonPath('solde', 40000);
        $this->assertSame(1, ClientAvoir::withoutGlobalScopes()->where('client_id', $this->client->id)->where('type', 'utilisation')->count());
        $this->getJson("/api/factures/{$this->facture($r['id'])->id}")->assertJsonPath('reste', 205000);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_deposit_pays_the_single_invoice_of_a_dossier(): void
    {
        $this->postJson('/api/avoirs', ['client_id' => $this->client->id, 'type' => 'depot', 'montant' => 500000])->assertCreated();
        $a = $this->billet(200000, 10000);
        $b = $this->billet(100000, 5000);
        $d = $this->postJson('/api/dossiers', ['client_id' => $this->client->id, 'titre' => 'Famille Sow', 'elements' => [
            ['type' => 'reservation', 'id' => $a['id']], ['type' => 'reservation', 'id' => $b['id']],
        ]])->assertCreated()->json();
        $g = $this->postJson("/api/dossiers/{$d['id']}/facture")->assertCreated()->json('facture');

        // La facture du dossier se trouve parmi celles à régler du client, et l'avoir la paie
        $ids = collect($this->getJson("/api/factures?client_id={$this->client->id}&etat=a_regler&per_page=30")->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($g['id']));
        $this->postJson('/api/avoirs', ['client_id' => $this->client->id, 'type' => 'utilisation', 'montant' => 250000, 'facture_id' => $g['id']])->assertCreated();
        $this->getJson("/api/clients/{$this->client->id}/solde-avoir")->assertJsonPath('solde', 250000);
        $this->getJson("/api/factures/{$g['id']}")->assertJsonPath('reste', 65000);
    }
}
