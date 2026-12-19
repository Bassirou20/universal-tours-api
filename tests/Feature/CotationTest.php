<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Depense;
use App\Models\Reservation;
use App\Models\User;
use App\Services\CotationCalculator;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Module de cotation : calcul (exemple « Sene-Gambia Essentials » du fichier
 * Excel d'Universal Tours), réglages par agence, API, conversion en réservation, PDF.
 */
class CotationTest extends TestCase
{
    private User $owner;
    private int $agencyId;
    private Client $client;

    /** Lignes de l'exemple Excel « Sene-Gambia Essentials – 4J/3N ». */
    private const LIGNES_EXCEL = [
        ['categorie' => 'Transport',   'prestation' => 'Bus Toyota Coaster (4 jours)',     'cout_unitaire' => 430000, 'type' => 'fixe'],
        ['categorie' => 'Transfert',   'prestation' => 'Aéroport A/R (2 transferts)',      'cout_unitaire' => 80000,  'type' => 'fixe'],
        ['categorie' => 'Guide',       'prestation' => 'Guide / accompagnateur (4 jours)', 'cout_unitaire' => 120000, 'type' => 'fixe'],
        ['categorie' => 'Logistique',  'prestation' => 'Nuitées guide & chauffeur',        'cout_unitaire' => 391840, 'type' => 'fixe'],
        ['categorie' => 'Hébergement', 'prestation' => 'Hôtel Madrague (2 nuits DP)',      'cout_unitaire' => 163000, 'type' => 'variable'],
        ['categorie' => 'Hébergement', 'prestation' => 'Les Palétuviers (1 nuit PC)',      'cout_unitaire' => 79170,  'type' => 'variable', 'note' => 'Remise 30% incluse'],
        ['categorie' => 'Hébergement', 'prestation' => 'Keur Saloum (1 nuit DP)',          'cout_unitaire' => 62000,  'type' => 'variable'],
        ['categorie' => 'Hébergement', 'prestation' => 'Bakadji (1 nuit DP)',              'cout_unitaire' => 120000, 'type' => 'variable'],
        ['categorie' => 'Repas',       'prestation' => 'Déjeuners Gorée et Diourbel',      'cout_unitaire' => 30000,  'type' => 'variable'],
        ['categorie' => 'Excursion',   'prestation' => 'Gorée (traversée + entrée)',       'cout_unitaire' => 8000,   'type' => 'variable'],
        ['categorie' => 'Excursion',   'prestation' => 'Delta du Saloum',                  'cout_unitaire' => 9000,   'type' => 'variable'],
        ['categorie' => 'Excursion',   'prestation' => 'Fathala (safari + balade)',        'cout_unitaire' => 38000,  'type' => 'variable'],
        ['categorie' => 'Excursion',   'prestation' => 'Île James / Juffureh',             'cout_unitaire' => 10000,  'type' => 'variable'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();

        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        $agency = Agency::create([
            'name'            => 'Cotation ' . Str::random(4),
            'slug'            => 'cotation-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $prefix,
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);
        $this->agencyId = $agency->id;

        $this->owner = User::create([
            'agency_id' => $agency->id,
            'nom'       => 'Owner',
            'prenom'    => 'Cot',
            'email'     => 'owner-' . Str::lower(Str::random(10)) . '@test.local',
            'password'  => Hash::make('password'),
            'role'      => User::ROLE_OWNER,
            'actif'     => true,
        ]);

        Tenant::set($this->agencyId, false);
        $this->client = Client::create(['nom' => 'Groupe Test', 'telephone' => '+221770000000']);
        Tenant::reset();

        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'titre'          => 'Sene-Gambia Essentials – 4J/3N',
            'client_id'      => $this->client->id,
            'pax_payants'    => 11,
            'gratuites'      => 0,
            'marge_pct'      => 18,
            'commission_pct' => 0,
            'frais_dossier'  => 75000,
            'imprevus'       => 50000,
            'arrondi'        => 5000,
            'taux_eur'       => 655.957,
            'lignes'         => self::LIGNES_EXCEL,
        ], $overrides);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function calculator_matches_the_excel_example_with_corrected_formulas(): void
    {
        $c = CotationCalculator::compute($this->payload(), self::LIGNES_EXCEL);

        $this->assertSame(519170.0, $c['variable_par_voyageur']);
        $this->assertSame(1021840.0, $c['fixe_lignes']);
        $this->assertSame(5710870.0, $c['cout_variable']);   // 519 170 × 11 voyageurs
        $this->assertSame(1096840.0, $c['cout_fixe']);       // + 75 000 frais de dossier
        $this->assertSame(6857710.0, $c['cout_complet']);    // + 50 000 imprévus
        $this->assertSame(1234387.8, $c['marge']);           // 18 % du coût complet
        $this->assertSame(740000.0, $c['prix_par_pax']);     // 735 645,25 arrondi à 5 000
        $this->assertSame(8140000.0, $c['prix_total']);

        // Gratuités : elles voyagent (coûts variables) mais ne paient pas → prix / payant plus élevé
        $avecGratuite = CotationCalculator::compute($this->payload(['gratuites' => 1]), self::LIGNES_EXCEL);
        $this->assertSame(12, $avecGratuite['voyageurs']);
        $this->assertGreaterThan(740000.0, $avecGratuite['prix_par_pax']);

        // Simulation : plus le groupe est grand, plus le prix par personne baisse
        $prix = array_column($c['simulation'], 'prix_par_pax', 'pax_payants');
        $this->assertArrayHasKey(11, $prix);
        $this->assertGreaterThan($prix[40], $prix[2]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function cotation_can_be_created_read_and_updated(): void
    {
        $res = $this->postJson('/api/cotations', $this->payload())->assertCreated();

        $res->assertJsonPath('statut', 'brouillon')
            ->assertJsonMissingPath('is_modele')
            ->assertJsonPath('calcul.prix_par_pax', 740000)
            ->assertJsonPath('prix_total', 8140000)
            ->assertJsonCount(13, 'lignes');
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{3}-COT-\d{6}-001$/', $res->json('reference'));

        $id = $res->json('id');
        $this->putJson("/api/cotations/{$id}", ['pax_payants' => 20, 'statut' => 'envoyee'])
            ->assertOk()
            ->assertJsonPath('statut', 'envoyee')
            ->assertJsonPath('pax_payants', 20)
            ->assertJsonCount(13, 'lignes'); // lignes conservées si non envoyées

        $this->getJson('/api/cotations')->assertOk()->assertJsonPath('total', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function validation_messages_are_explicit(): void
    {
        $this->postJson('/api/cotations', ['lignes' => [['type' => 'variable']]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['titre', 'pax_payants', 'lignes.0.prestation', 'lignes.0.cout_unitaire']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_cotation_can_be_duplicated_to_start_a_new_one(): void
    {
        $a = $this->postJson('/api/cotations', $this->payload(['valide_jusqu_au' => now()->addDays(10)->toDateString(), 'statut' => 'envoyee']))->assertCreated();
        $copy = $this->postJson("/api/cotations/{$a->json('id')}/dupliquer")->assertCreated()
            ->assertJsonPath('statut', 'brouillon')->assertJsonPath('client_id', $this->client->id)
            ->assertJsonPath('valide_jusqu_au', null)->assertJsonPath('calcul.prix_par_pax', 740000)->assertJsonCount(13, 'lignes');
        $this->assertNotSame($a->json('reference'), $copy->json('reference'));

        $liste = $this->getJson('/api/cotations')->assertOk()->assertJsonPath('total', 2);
        $this->assertSame(1, $liste->json('counts.brouillon'));
        $this->assertSame(1, $liste->json('counts.envoyee'));
        $this->getJson('/api/cotations?statut=envoyee')->assertJsonPath('total', 1)->assertJsonPath('counts.brouillon', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function gain_can_be_a_percentage_an_amount_per_person_or_for_the_group(): void
    {
        $base = ['pax_payants' => 10, 'gratuites' => 0, 'frais_dossier' => 0, 'imprevus' => 0, 'arrondi' => 0, 'commission_pct' => 0];
        $lignes = [['cout_unitaire' => 50000, 'type' => 'variable'], ['cout_unitaire' => 200000, 'type' => 'fixe']]; // 700 000
        $c = fn (array $o) => CotationCalculator::compute($o + $base, $lignes);

        $this->assertSame(84000.0, $c(['gain_mode' => 'pct', 'marge_pct' => 20])['prix_par_pax']);
        $this->assertSame(85000.0, $c(['gain_mode' => 'personne', 'gain_montant' => 15000])['prix_par_pax']);
        $this->assertSame(80000.0, $c(['gain_mode' => 'groupe', 'gain_montant' => 100000])['prix_par_pax']);

        // Prix imposé : le gain en découle, même négatif ; pas d'arrondi
        $impose = $c(['gain_mode' => 'pct', 'marge_pct' => 20, 'prix_impose' => 91250, 'arrondi' => 5000]);
        $this->assertSame(91250.0, $impose['prix_par_pax']);
        $this->assertSame(212500.0, $impose['benefice']);
        $this->assertSame(-200000.0, $c(['prix_impose' => 50000])['benefice']);
        $this->assertSame(0.0, $c(['prix_impose' => 0])['prix_total'], 'Un prix de 0 est un prix imposé.');

        // Commission comprise dans le prix imposé : 10 % sur (coût + gain)
        $com = $c(['prix_impose' => 88000, 'commission_pct' => 10]);
        $this->assertSame(80000.0, $com['commission']);
        $this->assertSame(100000.0, $com['benefice']);

        // Sans euros
        $this->assertSame(0.0, $c(['taux_eur' => 0])['prix_par_pax_eur']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function each_agency_has_its_own_settings(): void
    {
        // Nouvelle agence : version simple, aucun réglage d'Universal Tours
        $this->getJson('/api/agency/me')->assertOk()
            ->assertJsonPath('cotation_reglages.gain_mode', 'pct')->assertJsonPath('cotation_reglages.gain_valeur', 0)
            ->assertJsonPath('cotation_reglages.options.frais_dossier', false)->assertJsonPath('cotation_reglages.options.arrondi', true);

        $simple = ['titre' => 'Excursion', 'pax_payants' => 10, 'lignes' => [['prestation' => 'Bus', 'cout_unitaire' => 200100, 'type' => 'fixe']]];
        $this->postJson('/api/cotations', $simple)->assertCreated()
            ->assertJsonPath('marge_pct', 0)->assertJsonPath('frais_dossier', 0)->assertJsonPath('imprevus', 0)
            ->assertJsonPath('taux_eur', 0)->assertJsonPath('lignes.0.categorie', null)
            ->assertJsonPath('calcul.prix_par_pax', 20500); // 20 010 arrondi à 500

        $this->patchJson('/api/agency/me', ['cotation_reglages' => [
            'gain_mode' => 'personne', 'gain_valeur' => 15000,
            'options' => ['frais_dossier' => true, 'arrondi' => false], 'frais_dossier' => 25000, 'imprevus' => 99000, 'intrus' => 1,
        ]])->assertOk()->assertJsonPath('cotation_reglages.gain_mode', 'personne')->assertJsonMissingPath('cotation_reglages.intrus');

        $c = $this->postJson('/api/cotations', $simple)->assertCreated()
            ->assertJsonPath('gain_mode', 'personne')->assertJsonPath('gain_montant', 15000)
            ->assertJsonPath('frais_dossier', 25000)
            ->assertJsonPath('imprevus', 0)  // option désactivée : sa valeur ne compte pas
            ->assertJsonPath('calcul.prix_par_pax', 37510);

        // Formulaire complet, comme l'écran l'envoie : le journal ne déborde pas
        $tout = array_merge($this->getJson('/api/agency/me')->json(), ['address' => 'Dakar', 'invoice_footer' => 'Pied', 'legal_mentions' => 'NINEA', 'phone' => '77 000 00 00', 'email_contact' => 'a@b.test',
            'paiement_mobile' => '1', 'paiement_virement' => '2', 'paiement_especes' => '3', 'paiement_whatsapp' => '4', 'timezone' => 'Europe/Paris', 'currency' => 'EUR', 'language' => 'en', 'primary_color' => '#112233']);
        $tout['cotation_reglages']['conditions'] = 'Acompte';
        $this->patchJson('/api/agency/me', array_intersect_key($tout, array_flip(['name', 'address', 'invoice_footer', 'legal_mentions', 'phone', 'email_contact', 'paiement_mobile', 'paiement_virement',
            'paiement_especes', 'paiement_whatsapp', 'timezone', 'currency', 'language', 'primary_color', 'cotation_reglages'])))->assertOk();

        // Changer les réglages ne change pas les cotations enregistrées
        $this->patchJson('/api/agency/me', ['cotation_reglages' => ['gain_mode' => 'pct', 'gain_valeur' => 50]])->assertOk();
        $this->getJson("/api/cotations/{$c->json('id')}")->assertJsonPath('calcul.prix_par_pax', 37510);

        $this->patchJson('/api/agency/me', ['cotation_reglages' => ['gain_mode' => 'pct', 'gain_valeur' => 15000]])->assertStatus(422);
        $this->patchJson('/api/agency/me', ['cotation_reglages' => ['gain_mode' => 'hasard', 'gain_valeur' => 1]])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function accepted_cotation_records_its_costs_as_expenses_to_pay(): void
    {
        $id = $this->postJson('/api/cotations', [
            'titre' => 'Saloum', 'client_id' => $this->client->id, 'pax_payants' => 10, 'gratuites' => 1, 'marge_pct' => 10, 'gain_mode' => 'pct',
            'frais_dossier' => 20000, 'imprevus' => 30000, 'commission_pct' => 10, 'arrondi' => 0,
            'date_debut' => now()->addDays(15)->toDateString(), 'date_fin' => now()->addDays(17)->toDateString(),
            'lignes' => [
                ['categorie' => 'Hébergement', 'prestation' => 'Hôtel', 'fournisseur' => 'Lodge', 'cout_unitaire' => 20000, 'quantite' => 2, 'type' => 'variable'],
                ['prestation' => 'Bus', 'cout_unitaire' => 180000, 'type' => 'fixe'],
                ['prestation' => 'Offert', 'cout_unitaire' => 0, 'type' => 'fixe'],
            ],
        ])->assertCreated()->json('id');

        $res = $this->postJson("/api/cotations/{$id}/convertir")->assertCreated()->assertJsonPath('depenses', 3);
        $iid = $res->json('inscription.id');
        $did = $this->getJson("/api/inscriptions/{$iid}")->json('depart.id');
        $dep = fn () => Depense::withoutGlobalScopes()->where('depart_id', $did)->orderBy('id')->get();

        $this->assertEquals([440000, 180000], $dep()->take(2)->pluck('montant')->map(fn ($m) => (float) $m)->all(), '2 × 20 000 × 11 voyageurs, puis le bus.');
        $this->assertSame('hotel_externe', $dep()[0]->categorie);
        $this->assertSame('Lodge', $dep()[0]->fournisseur_nom);
        $this->assertTrue($dep()->every(fn ($d) => $d->statut === 'en_attente' && $d->source === 'cotation'));
        $this->assertSame($res->json('cotation.date_debut'), $this->getJson("/api/departs/{$did}")->assertJsonPath('prive', true)->json('date_depart'));

        // Le prix réel se corrige à la main, contrairement au prix d'achat d'un billet
        $this->putJson("/api/depenses/{$dep()[1]->id}", ['montant' => 175000, 'statut' => 'paye'])->assertOk();
        $this->assertEquals(175000, $dep()[1]->montant);

        // Inscription annulée : le bus payé reste, le reste disparaît
        $this->postJson("/api/inscriptions/{$iid}/annuler")->assertSuccessful();
        $this->assertCount(1, $dep());
        $this->assertSame('paye', $dep()[0]->statut);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function no_expense_without_the_expenses_module(): void
    {
        // Formule sans le module « Fournisseurs et dépenses » (repli d'une formule inconnue).
        Agency::whereKey($this->agencyId)->update(['plan' => 'formule-inconnue']);
        $id = $this->postJson('/api/cotations', $this->payload(['date_debut' => now()->addDays(10)->toDateString(), 'date_fin' => null]))->json('id');
        $this->postJson("/api/cotations/{$id}/convertir")->assertCreated()->assertJsonPath('depenses', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function accepted_cotation_becomes_an_inscription_with_invoice_and_no_reservation(): void
    {
        $id = $this->postJson('/api/cotations', $this->payload(['gratuites' => 1, 'date_debut' => now()->addDays(10)->toDateString(), 'date_fin' => null]))->json('id');

        $res = $this->postJson("/api/cotations/{$id}/convertir")->assertCreated();
        $iid = $res->json('inscription.id');

        $res->assertJsonPath('cotation.statut', 'acceptee')
            ->assertJsonPath('cotation.inscription_id', $iid)->assertJsonPath('cotation.reservation_id', null);

        Tenant::set($this->agencyId, false);
        $this->assertSame(0, Reservation::count());
        $this->assertSame(1, \App\Models\Facture::where('inscription_id', $iid)->count());
        Tenant::reset();
        $i = $this->getJson("/api/inscriptions/{$iid}")->json();
        $this->assertSame(12, $i['nb_places']); // 11 payants + 1 gratuité
        $this->assertEquals($res->json('cotation.prix_total'), $i['montant_total']);
        $this->assertEquals($i['montant_total'], $i['facture']['montant_total']);
        // Le voyage sur mesure n'encombre pas les programmes vendus
        $this->assertSame(0, $this->getJson('/api/voyages')->json('total'));

        // Sans date de départ : expliqué, rien n'est créé
        $sans = $this->postJson('/api/cotations', $this->payload(['date_debut' => null, 'date_fin' => null]))->json('id');
        $this->postJson("/api/cotations/{$sans}/convertir")->assertStatus(422)->assertJsonValidationErrors('date_debut');

        // Pas de double conversion
        $this->postJson("/api/cotations/{$id}/convertir")->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function client_pdf_is_generated(): void
    {
        $id = $this->postJson('/api/cotations', $this->payload())->json('id');
        $this->get("/api/cotations/{$id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');

        // Le client voit le service et son total, rien de la cotation
        $c = \App\Models\Cotation::withoutGlobalScopes()->find($this->postJson('/api/cotations', [
            'titre' => 'Circuit Démo', 'pax_payants' => 4, 'gratuites' => 1, 'gain_mode' => 'groupe', 'gain_montant' => 47913, 'arrondi' => 0, 'taux_eur' => 0, 'notes' => 'SECRET', 'lignes' => [['categorie' => 'Hébergement', 'prestation' => 'Guide local', 'fournisseur' => 'Lodge X', 'cout_unitaire' => 123456, 'type' => 'fixe']],
        ])->json('id'));
        $html = view('pdf.cotation', ['cotation' => $c, 'calcul' => $c->calcul(), 'agency' => Agency::find($this->agencyId), 'logoPath' => null])->render();
        $this->assertStringNotContainsString('Ce qui est inclus', $html);
        $calcul = $c->calcul();
        $this->assertStringContainsString('Circuit Démo', $html);
        $this->assertStringContainsString('5 voyageurs', $html);
        $this->assertStringContainsString(number_format($calcul['prix_total'], 0, ',', ' '), $html);
        $parPersonne = number_format($calcul['prix_par_pax'], 0, ',', ' ');
        foreach (['Guide local', 'Hébergement', 'Lodge X', 'SECRET', 'par personne', 'gratuité', $parPersonne, ' EUR', '123 456', '123456', '47 913', '47913'] as $interne) {
            $this->assertStringNotContainsString($interne, $html);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_agency_can_describe_what_is_included(): void
    {
        $id = $this->postJson('/api/cotations', $this->payload(['inclus' => "- Hôtel 4 étoiles\n\n• Transferts <b>privés</b>\nGuide"]))->assertCreated()->json('id');
        $c = \App\Models\Cotation::withoutGlobalScopes()->find($id);
        $html = view('pdf.cotation', ['cotation' => $c, 'calcul' => $c->calcul(), 'agency' => Agency::find($this->agencyId), 'logoPath' => null])->render();
        $this->assertStringContainsString('Ce qui est inclus', $html);
        $this->assertStringContainsString('<li>Hôtel 4 étoiles</li>', $html);
        $this->assertStringContainsString('<li>Transferts &lt;b&gt;privés&lt;/b&gt;</li>', $html, 'Le texte est échappé.');
        $this->assertSame(3, substr_count($html, '<li>'), 'Lignes vides ignorées, aucune ligne de coût.');
        $this->assertStringNotContainsString('Bus Toyota Coaster', $html);

        $this->postJson("/api/cotations/{$id}/dupliquer")->assertCreated()->assertJsonPath('inclus', $c->inclus);
        $this->putJson("/api/cotations/{$id}", ['inclus' => null])->assertOk()->assertJsonPath('inclus', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function another_agency_cannot_see_the_cotation(): void
    {
        $id = $this->postJson('/api/cotations', $this->payload())->json('id');

        $other = Agency::create([
            'name' => 'Autre ' . Str::random(4), 'slug' => 'autre-' . Str::lower(Str::random(8)),
            'ref_prefix' => 'Z' . strtoupper(Str::random(2)), 'plan' => Agency::PLAN_STANDARD,
            'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $intrus = User::create([
            'agency_id' => $other->id, 'nom' => 'Intrus', 'prenom' => 'X',
            'email' => 'intrus-' . Str::lower(Str::random(10)) . '@test.local',
            'password' => Hash::make('password'), 'role' => User::ROLE_OWNER, 'actif' => true,
        ]);

        app('auth')->forgetGuards();
        $this->actingAs($intrus, 'sanctum');
        $this->getJson("/api/cotations/{$id}")->assertNotFound();
        $this->getJson('/api/cotations')->assertJsonPath('total', 0);
    }
}
