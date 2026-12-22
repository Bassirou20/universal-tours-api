<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Cotation;
use App\Models\Depense;
use App\Models\User;
use App\Services\CotationCalculator;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Cotation complète : unités (nuits, chambres, véhicules), coûts en euros, enfants et
 * chambres individuelles, formules, programme jour par jour, photo, suggestions de
 * prestations, relances et expiration.
 */
class CotationAvanceeTest extends TestCase
{
    private User $owner;
    private int $agencyId;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();

        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        $agency = Agency::create([
            'name' => 'Cotation+ ' . Str::random(4), 'slug' => 'cotation-plus-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $this->agencyId = $agency->id;
        $this->owner = User::create([
            'agency_id' => $agency->id, 'nom' => 'Owner', 'prenom' => 'Cot', 'email' => 'owner-' . Str::lower(Str::random(10)) . '@test.local',
            'password' => Hash::make('password'), 'role' => User::ROLE_OWNER, 'actif' => true,
        ]);

        Tenant::set($this->agencyId, false);
        $this->client = Client::create(['nom' => 'Diop', 'prenom' => 'Awa', 'telephone' => '+221770000001']);
        Tenant::reset();

        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function base(array $o = []): array
    {
        return $o + [
            'titre' => 'Circuit Saloum', 'client_id' => $this->client->id, 'pax_payants' => 10, 'gratuites' => 0,
            'gain_mode' => 'pct', 'marge_pct' => 0, 'frais_dossier' => 0, 'imprevus' => 0, 'commission_pct' => 0, 'arrondi' => 0, 'taux_eur' => 655.957,
        ];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function nights_rooms_vehicles_and_euros_are_counted(): void
    {
        $lignes = [
            ['prestation' => 'Hôtel', 'type' => 'chambre', 'capacite' => 2, 'cout_unitaire' => 60000, 'quantite' => 3, 'unite' => 'nuit'],
            ['prestation' => 'Minibus', 'type' => 'vehicule', 'capacite' => 4, 'cout_unitaire' => 50000, 'quantite' => 2, 'unite' => 'jour'],
            ['prestation' => 'Guide', 'type' => 'fixe', 'cout_unitaire' => 40000, 'quantite' => 2, 'unite' => 'jour'],
            ['prestation' => 'Entrée musée', 'type' => 'variable', 'cout_unitaire' => 10, 'devise' => 'EUR'],
        ];
        $c = CotationCalculator::compute($this->base(), $lignes);

        // 90 000 de chambre + 6 559,57 d'entrée par personne ; 3 minibus et le guide partagés (38 000)
        $this->assertSame(96559.57, $c['variable_par_voyageur']);
        $this->assertSame(380000.0, $c['fixe_lignes']);
        $this->assertSame(1345595.7, $c['cout_complet']);
        $this->assertSame(134560.0, $c['prix_par_pax']);
        $this->assertSame([900000.0, 300000.0, 80000.0, 65595.7], $c['montants']);

        // Moins de voyageurs, moins de minibus
        $prix = array_column($c['simulation'], 'prix_par_pax', 'pax_payants');
        $this->assertSame(186560.0, $prix[2]);  // 1 minibus
        $this->assertSame(123560.0, $prix[40]); // 10 minibus

        // Taux de la cotation à 0 (pas de prix en euros) : la parité fixe convertit quand même
        $sansEuros = CotationCalculator::compute($this->base(['taux_eur' => 0]), $lignes);
        $this->assertSame(65595.7, $sansEuros['montants'][3]);
        $this->assertSame(0.0, $sansEuros['prix_par_pax_eur']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function children_and_single_rooms_have_their_own_price(): void
    {
        $o = $this->base(['pax_payants' => 4, 'individuelles' => 1, 'enfants' => 2, 'marge_pct' => 10,
            'date_debut' => now()->addDays(20)->toDateString(), 'date_fin' => now()->addDays(22)->toDateString()]);
        $lignes = [
            ['prestation' => 'Hôtel', 'type' => 'chambre', 'capacite' => 2, 'cout_unitaire' => 50000, 'quantite' => 2, 'unite' => 'nuit',
                'cout_individuelle' => 80000, 'cout_enfant' => 10000],
            ['prestation' => 'Pirogue', 'type' => 'variable', 'cout_unitaire' => 20000, 'cout_enfant' => 10000],
            ['prestation' => 'Bus', 'type' => 'fixe', 'cout_unitaire' => 120000],
        ];
        $c = CotationCalculator::compute($o, $lignes);

        $this->assertSame(570000.0, $c['cout_complet']);
        $this->assertSame(99000.0, $c['prix_par_pax']);           // (70 000 + 20 000 de bus) + 10 %
        $this->assertSame(220000.0, $c['prix_individuelle']);     // chambre entière en individuelle
        $this->assertSame(121000.0, $c['supplement_individuelle']);
        $this->assertSame(55000.0, $c['prix_enfant']);
        $this->assertSame(627000.0, $c['prix_total']);            // 3 × 99 000 + 220 000 + 2 × 55 000
        $this->assertSame(57000.0, $c['benefice']);
        $this->assertSame([350000.0, 100000.0, 120000.0], $c['montants']);

        // Pas plus de chambres individuelles que d'adultes
        $this->postJson('/api/cotations', ['individuelles' => 5, 'lignes' => $lignes] + $o)->assertStatus(422)->assertJsonValidationErrors('individuelles');

        // Acceptée : un tarif par sorte de voyageur, même total
        $id = $this->postJson('/api/cotations', $o + ['lignes' => $lignes])->assertCreated()->assertJsonPath('calcul.prix_total', 627000)->json('id');
        $iid = $this->postJson("/api/cotations/{$id}/convertir")->assertCreated()->json('inscription.id');
        $i = $this->getJson("/api/inscriptions/{$iid}")->json();
        $this->assertSame(6, $i['nb_places']);
        $this->assertEquals(627000, $i['montant_total']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_hotel_can_be_counted_in_single_rooms(): void
    {
        // Même cas que calcul.test.ts : chacun paie sa chambre, sans supplément à part
        $o = $this->base(['pax_payants' => 3, 'individuelles' => 1, 'date_debut' => now()->addDays(20)->toDateString()]);
        $lignes = [
            ['prestation' => 'Hôtel', 'type' => 'chambre', 'capacite' => 1, 'cout_unitaire' => 40000, 'quantite' => 2, 'unite' => 'nuit'],
            ['prestation' => 'Pirogue', 'type' => 'variable', 'cout_unitaire' => 20000],
        ];
        $c = CotationCalculator::compute($o, $lignes);
        $this->assertSame([240000.0, 60000.0], $c['montants']);
        $this->assertSame(300000.0, $c['cout_complet']);
        $this->assertSame(100000.0, $c['prix_par_pax']);
        $this->assertSame(100000.0, $c['prix_individuelle']);
        $this->assertSame(0.0, $c['supplement_individuelle']);

        // Enregistrée telle quelle : la chambre single reste une chambre pour une personne
        $id = $this->postJson('/api/cotations', $o + ['lignes' => $lignes])->assertCreated()->assertJsonPath('calcul.prix_total', 300000)->json('id');
        $this->assertSame(1, (int) \App\Models\CotationLigne::where('cotation_id', $id)->where('prestation', 'Hôtel')->value('capacite'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function formulas_have_their_own_lines_and_price_and_the_client_picks_one(): void
    {
        $id = $this->postJson('/api/cotations', $this->base([
            'pax_payants' => 2, 'date_debut' => now()->addDays(30)->toDateString(),
            'formules' => [['cle' => 'a', 'nom' => 'Confort'], ['cle' => 'b', 'nom' => 'Prestige', 'prix_impose' => 150000]],
            'lignes' => [
                ['prestation' => 'Transferts', 'type' => 'variable', 'cout_unitaire' => 20000],
                ['prestation' => 'Hôtel 3 étoiles', 'type' => 'variable', 'cout_unitaire' => 30000, 'formule' => 'a'],
                ['prestation' => 'Hôtel 5 étoiles', 'type' => 'variable', 'cout_unitaire' => 60000, 'formule' => 'b'],
            ],
        ]))->assertCreated()
            ->assertJsonCount(2, 'calcul.formules')
            ->assertJsonPath('calcul.formules.0.nom', 'Confort')
            ->assertJsonPath('calcul.formules.0.prix_total', 100000)
            ->assertJsonPath('calcul.formules.1.prix_total', 300000)
            ->assertJsonPath('calcul.formules.1.benefice', 140000)
            ->assertJsonPath('calcul.formules.0.montants', [40000, 60000, null])
            ->assertJsonPath('prix_total', 100000) // la liste montre la première tant que rien n'est choisi
            ->json('id');

        // Une seule formule : la cotation n'a qu'un prix
        $seule = $this->postJson('/api/cotations', $this->base(['formules' => [['cle' => 'a', 'nom' => 'Unique']], 'lignes' => []]))->assertCreated();
        $this->assertNull($seule->json('formules'));

        $this->postJson("/api/cotations/{$id}/convertir")->assertStatus(422)->assertJsonValidationErrors('formule');
        $res = $this->postJson("/api/cotations/{$id}/convertir", ['formule' => 'b'])->assertCreated()
            ->assertJsonPath('cotation.formule_choisie', 'b')
            ->assertJsonPath('cotation.prix_total', 300000)
            ->assertJsonPath('depenses', 2);
        $i = $this->getJson("/api/inscriptions/{$res->json('inscription.id')}")->json();
        $this->assertEquals(300000, $i['montant_total']);
        $did = $i['depart']['id'];
        $this->assertEquals([40000, 120000], Depense::withoutGlobalScopes()->where('depart_id', $did)->orderBy('id')->pluck('montant')->map(fn ($m) => (float) $m)->all());
        $this->assertStringContainsString('(Prestige)', $i['depart']['voyage']['nom'] ?? $this->getJson("/api/departs/{$did}")->json('voyage.nom'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_proposal_shows_the_programme_and_each_formula_total_only(): void
    {
        $id = $this->postJson('/api/cotations', $this->base([
            'pax_payants' => 3, 'gratuites' => 1, 'enfants' => 1, 'arrondi' => 1000, 'marge_pct' => 15, 'taux_eur' => 0,
            'date_debut' => '2027-01-11', 'date_fin' => '2027-01-13',
            'programme' => [
                ['titre' => 'Dakar – Saloum', 'texte' => "Route vers Ndangane.\nDéjeuner au campement."],
                ['titre' => '', 'texte' => ''],
                ['titre' => 'Îles du Saloum', 'texte' => 'Pirogue et villages.'],
            ],
            'formules' => [['cle' => 'a', 'nom' => 'Campement'], ['cle' => 'b', 'nom' => 'Lodge de luxe']],
            'lignes' => [
                ['prestation' => 'Pirogue Saloum', 'fournisseur' => 'GIE Pêcheurs', 'type' => 'fixe', 'cout_unitaire' => 75000],
                ['prestation' => 'Campement', 'type' => 'variable', 'cout_unitaire' => 25000, 'formule' => 'a'],
                ['prestation' => 'Lodge', 'type' => 'variable', 'cout_unitaire' => 90000, 'formule' => 'b'],
            ],
        ]))->assertCreated()->assertJsonCount(2, 'programme')->json('id');

        $c = Cotation::withoutGlobalScopes()->find($id);
        $calcul = $c->calcul();
        $html = view('pdf.cotation', ['cotation' => $c, 'calcul' => $calcul, 'agency' => Agency::find($this->agencyId), 'logoPath' => null, 'photoPath' => null])->render();

        foreach (['Programme jour par jour', 'Dakar – Saloum', 'Déjeuner au campement', 'Îles du Saloum', 'J2', 'Lundi 11 janvier', 'Nos formules',
            'Campement', 'Lodge de luxe', '4 adultes, 1 enfant', '3 jours, 2 nuits',
            number_format($calcul['formules'][0]['prix_total'], 0, ',', ' '), number_format($calcul['formules'][1]['prix_total'], 0, ',', ' ')] as $vu) {
            $this->assertStringContainsString($vu, $html);
        }
        foreach (['Pirogue Saloum', 'GIE Pêcheurs', 'gratuité', 'par personne', number_format($calcul['formules'][1]['prix_par_pax'], 0, ',', ' ')] as $interne) {
            $this->assertStringNotContainsString($interne, $html);
        }
        $this->get("/api/cotations/{$id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function costs_already_entered_are_suggested_with_their_latest_price(): void
    {
        $ligne = fn (int $prix) => ['prestation' => 'Hôtel Keur Saloum', 'fournisseur' => 'Keur Saloum', 'type' => 'chambre', 'capacite' => 2, 'unite' => 'nuit', 'cout_unitaire' => $prix];
        $this->postJson('/api/cotations', $this->base(['lignes' => [$ligne(55000), ['prestation' => 'Guide', 'type' => 'fixe', 'cout_unitaire' => 30000]]]))->assertCreated();
        $this->postJson('/api/cotations', $this->base(['lignes' => [$ligne(60000)]]))->assertCreated();

        $res = $this->getJson('/api/cotations/prestations?q=saloum')->assertOk()->assertJsonCount(1, 'data');
        $res->assertJsonPath('data.0.cout_unitaire', 60000)->assertJsonPath('data.0.type', 'chambre')->assertJsonPath('data.0.unite', 'nuit');
        $this->getJson('/api/cotations/prestations')->assertJsonCount(2, 'data');

        // Une autre agence ne voit pas ces prix
        $autre = Agency::create(['name' => 'Autre', 'slug' => 'autre-' . Str::lower(Str::random(8)), 'ref_prefix' => 'Z' . strtoupper(Str::random(2)),
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $u = User::create(['agency_id' => $autre->id, 'nom' => 'B', 'prenom' => 'A', 'email' => 'b-' . Str::lower(Str::random(8)) . '@test.local',
            'password' => Hash::make('password'), 'role' => User::ROLE_OWNER, 'actif' => true]);
        $this->actingAs($u, 'sanctum')->getJson('/api/cotations/prestations?q=saloum')->assertOk()->assertJsonCount(0, 'data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function sent_cotations_are_followed_up_then_expire(): void
    {
        // Sans la tâche « Relancer » (voir TacheTest), la page Rappels s'en charge
        Agency::find($this->agencyId)->update(['tache_reglages' => ['relance_cotation' => ['actif' => false, 'jours' => 3]]]);
        $creer = fn (array $o) => $this->postJson('/api/cotations', $this->base($o + ['lignes' => [['prestation' => 'Bus', 'type' => 'fixe', 'cout_unitaire' => 100000]]]))->json('id');

        $vieille = $creer(['titre' => 'Envoyée il y a 4 jours']);
        $this->putJson("/api/cotations/{$vieille}", ['statut' => 'envoyee'])->assertOk();
        $this->assertNotNull(Cotation::withoutGlobalScopes()->find($vieille)->envoyee_le);
        Cotation::withoutGlobalScopes()->whereKey($vieille)->update(['envoyee_le' => now()->subDays(4)]);

        $recente = $creer(['titre' => 'Envoyée hier', 'statut' => 'envoyee']);
        Cotation::withoutGlobalScopes()->whereKey($recente)->update(['envoyee_le' => now()->subDay()]);
        $creer(['titre' => 'Brouillon']);
        $perimee = $creer(['titre' => 'Périmée', 'statut' => 'envoyee', 'valide_jusqu_au' => now()->subDay()->toDateString()]);
        Cotation::withoutGlobalScopes()->whereKey($perimee)->update(['envoyee_le' => now()->subDays(10)]);

        $r = $this->getJson('/api/rappels')->assertOk()->assertJsonPath('regles.jours_cotation', 3);
        $this->assertSame([$vieille], array_column($r->json('rappels.cotations'), 'id'));
        $r->assertJsonPath('rappels.cotations.0.client', 'Awa Diop')->assertJsonPath('rappels.cotations.0.jours', 4)
            ->assertJsonPath('rappels.cotations.0.url', "/devis/{$vieille}")->assertJsonPath('rappels.cotations.0.montant', 100000);

        // Revenue en brouillon : plus de relance, plus de date d'envoi
        $this->putJson("/api/cotations/{$recente}", ['statut' => 'brouillon'])->assertOk()->assertJsonPath('envoyee_le', null);

        $this->artisan('cotations:expirer')->assertSuccessful();
        $statuts = Cotation::withoutGlobalScopes()->whereIn('id', [$vieille, $perimee])->pluck('statut', 'id');
        $this->assertSame('envoyee', $statuts[$vieille]);
        $this->assertSame('expiree', $statuts[$perimee]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_cover_photo_goes_on_the_proposal(): void
    {
        Storage::fake('local');
        $id = $this->postJson('/api/cotations', $this->base(['lignes' => []]))->json('id');

        $this->postJson("/api/cotations/{$id}/photo", ['photo' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])
            ->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->postJson("/api/cotations/{$id}/photo", ['photo' => UploadedFile::fake()->image('saloum.jpg', 2400, 1200)])->assertOk()->assertJsonPath('a_photo', true);

        $c = Cotation::withoutGlobalScopes()->find($id);
        $this->assertSame(1600, getimagesize($c->photoFilePath())[0], 'Réduite à 1 600 px de large.');
        $this->getJson("/api/cotations/{$id}")->assertJsonPath('a_photo', true)->assertJsonMissingPath('photo_path');
        $this->get("/api/cotations/{$id}/photo")->assertOk()->assertHeader('content-type', 'image/jpeg');
        $this->get("/api/cotations/{$id}/pdf")->assertOk();

        // La copie a sa propre photo
        $copie = $this->postJson("/api/cotations/{$id}/dupliquer")->assertCreated()->assertJsonPath('a_photo', true)->json('id');
        $this->deleteJson("/api/cotations/{$id}/photo")->assertOk()->assertJsonPath('a_photo', false);
        $this->get("/api/cotations/{$id}/photo")->assertNotFound();
        $this->get("/api/cotations/{$copie}/photo")->assertOk();
    }
}
