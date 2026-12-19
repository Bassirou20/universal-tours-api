<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Depense;
use App\Models\DepartPrestation;
use App\Models\Fournisseur;
use App\Models\Inscription;
use App\Models\Reservation;
use App\Models\User;
use App\Models\VoyageDepart;
use App\Services\Carnet;
use App\Services\Rappels;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Production d'un départ : prestations, coûts, bons d'échange, carnet, participants, rappels. */
class ProductionDepartTest extends TestCase
{
    private Agency $agence;
    private User $agent;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        [$this->agence, $this->agent, $this->client] = $this->agence();
        $this->actingAs($this->agent, 'sanctum'); // un agent fait tout le travail de production
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(string $plan = Agency::PLAN_PRO): array
    {
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $a = Agency::create(['name' => 'Production ' . Str::random(4), 'slug' => 'production-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => $plan, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $u = User::create(['agency_id' => $a->id, 'nom' => 'Agent', 'prenom' => 'Test', 'role' => User::ROLE_AGENT, 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password')]);
        Tenant::set($a->id, false);
        $c = Client::create(['agency_id' => $a->id, 'nom' => 'Sarr', 'prenom' => 'Fatou', 'telephone' => '770000001', 'email' => 'fatou@test.local']);
        Tenant::reset();

        return [$a, $u, $c];
    }

    private function depart(array $voyage = [], array $depart = []): array
    {
        $v = $this->postJson('/api/voyages', $voyage + ['categorie' => 'Circuit', 'nom' => 'Casamance', 'destination' => 'Ziguinchor',
            'tarifs' => [['libelle' => 'Adulte', 'prix' => 150000, 'personnes' => 1]]])->assertCreated()->json();

        return $this->postJson("/api/voyages/{$v['id']}/departs", $depart + ['date_depart' => now()->addDays(20)->toDateString(),
            'date_retour' => now()->addDays(24)->toDateString(), 'places' => 20])->assertCreated()->json();
    }

    private function inscrire(array $d, int $n = 2, array $o = []): array
    {
        return $this->postJson('/api/inscriptions', $o + ['depart_id' => $d['id'], 'client_id' => $this->client->id,
            'lignes' => [['tarif_id' => $d['tarifs'][0]['id'], 'quantite' => $n]]])->assertCreated()->json();
    }

    private function prestation(array $d, array $o = []): array
    {
        return $this->postJson("/api/departs/{$d['id']}/prestations", $o + ['categorie' => 'Hébergement', 'libelle' => '3 nuits au bord du fleuve'])->assertCreated()->json();
    }

    /** Texte d'une vue telle que le PDF la reçoit. */
    private function vue(string $nom, array $donnees): string
    {
        return html_entity_decode(strip_tags(view("pdf.{$nom}", $donnees + ['agency' => $this->agence, 'logoPath' => null])->render()), ENT_QUOTES);
    }

    #[Test]
    public function services_are_followed_from_request_to_booking(): void
    {
        $d = $this->depart();
        $p = $this->prestation($d, ['fournisseur_nom' => 'Hôtel Kadiandoumagne', 'date_debut' => now()->addDays(20)->toDateString(), 'date_fin' => now()->addDays(23)->toDateString()]);
        $this->assertSame('a_reserver', $p['statut']);
        // Le nouveau fournisseur est enregistré, au bon type
        $this->assertSame('hotels', Fournisseur::withoutGlobalScopes()->find($p['fournisseur_id'])->type);
        $bus = $this->prestation($d, ['categorie' => 'Transport', 'libelle' => 'Bus Dakar Ziguinchor']);

        // Une option sans date limite ne veut rien dire
        $this->putJson("/api/prestations/{$p['id']}", ['statut' => 'option'])->assertStatus(422)->assertJsonValidationErrors('option_jusqu_au');
        $this->putJson("/api/prestations/{$p['id']}", ['statut' => 'option', 'option_jusqu_au' => now()->addDays(5)->toDateString()])->assertOk()
            ->assertJsonPath('option_jusqu_au', now()->addDays(5)->toDateString());
        // Réservée : l'option disparaît
        $this->putJson("/api/prestations/{$p['id']}", ['statut' => 'reservee', 'numero_confirmation' => 'KAD-88'])->assertOk()
            ->assertJsonPath('option_jusqu_au', null)->assertJsonPath('numero_confirmation', 'KAD-88');
        $this->assertSame(['total' => 2, 'reservees' => 1], $this->getJson('/api/departs')->json('data.0.production'));

        // Tout passer d'un coup, sans toucher les prestations d'un autre départ
        $autre = $this->prestation($this->depart(['nom' => 'Saloum']));
        $this->postJson("/api/departs/{$d['id']}/prestations/statut", ['ids' => [$p['id'], $bus['id'], $autre['id']], 'statut' => 'en_attente'])
            ->assertOk()->assertJsonPath('modifiees', 2);
        $this->assertSame('a_reserver', DepartPrestation::withoutGlobalScopes()->find($autre['id'])->statut);
        $this->assertSame(['en_attente', 'en_attente'], array_column($this->getJson("/api/departs/{$d['id']}")->json('prestations'), 'statut'));

        $this->putJson("/api/prestations/{$p['id']}", ['date_fin' => now()->toDateString()])->assertStatus(422);
        $this->postJson("/api/departs/{$d['id']}/prestations", ['categorie' => 'Hôtel 5 étoiles', 'libelle' => ''])->assertStatus(422)->assertJsonValidationErrors(['categorie', 'libelle']);
    }

    #[Test]
    public function the_purchase_price_is_the_cost_of_the_departure(): void
    {
        $d = $this->depart();
        $p = $this->prestation($d, ['cout' => 240000, 'fournisseur_nom' => 'Hôtel du Fleuve']);
        $this->assertEquals(240000, $p['cout']);
        $f = $this->getJson("/api/departs/{$d['id']}")->json();
        $this->assertCount(1, $f['depenses']);
        $this->assertSame(['hotel_externe', 'Hôtel du Fleuve', 'en_attente'], [$f['depenses'][0]['categorie'], $f['depenses'][0]['fournisseur_nom'], $f['depenses'][0]['statut']]);
        $this->assertEquals(240000, $f['bilan']['couts']);

        // Le même coût est corrigé, jamais doublé ; le nom suit
        $this->putJson("/api/prestations/{$p['id']}", ['cout' => 250000, 'libelle' => '4 nuits'])->assertOk();
        $depense = Depense::withoutGlobalScopes()->where('depart_id', $d['id'])->sole();
        $this->assertSame(['4 nuits', 250000.0], [$depense->libelle, (float) $depense->montant]);

        // Payé : le montant se corrige dans Dépenses, le reste de la prestation se modifie
        $depense->update(['statut' => 'paye']);
        $this->putJson("/api/prestations/{$p['id']}", ['cout' => 1])->assertStatus(422)->assertJsonValidationErrors('cout');
        $this->putJson("/api/prestations/{$p['id']}", ['cout' => 250000, 'statut' => 'reservee'])->assertOk()->assertJsonPath('cout_paye', true);
        $this->deleteJson("/api/prestations/{$p['id']}")->assertOk();
        $this->assertNotNull(Depense::withoutGlobalScopes()->find($depense->id), 'Un coût payé reste dans les comptes.');

        // Pas payé : il part avec la prestation
        $q = $this->prestation($d, ['cout' => 10000]);
        $this->deleteJson("/api/prestations/{$q['id']}")->assertOk();
        $this->assertSame(1, Depense::withoutGlobalScopes()->where('depart_id', $d['id'])->count());
    }

    #[Test]
    public function nothing_is_typed_twice(): void
    {
        $d = $this->depart();
        $this->postJson('/api/depenses', ['libelle' => 'Location du bus', 'categorie' => 'transport', 'montant' => 90000, 'statut' => 'en_attente', 'fournisseur_nom' => 'Transair',
            'date_depense' => now()->toDateString(), 'depart_id' => $d['id']])->assertCreated();
        $this->assertSame(1, $this->getJson("/api/departs/{$d['id']}")->json('reprise.couts'));
        $this->postJson("/api/departs/{$d['id']}/prestations/reprendre", ['source' => 'couts'])->assertCreated()->assertJsonPath('ajoutees', 1);
        $this->postJson("/api/departs/{$d['id']}/prestations/reprendre", ['source' => 'couts'])->assertCreated()->assertJsonPath('ajoutees', 0);
        $p = $this->getJson("/api/departs/{$d['id']}")->json('prestations.0');
        $this->assertSame(['Transport', 'Location du bus', 'Transair'], [$p['categorie'], $p['libelle'], $p['fournisseur_nom']]);
        $this->assertEquals(90000, $p['cout']);
        $this->putJson("/api/prestations/{$p['id']}", ['statut' => 'reservee', 'numero_confirmation' => 'T-1', 'date_debut' => $d['date_depart'], 'heure' => '06:30'])->assertOk();

        // Le départ suivant reprend tout, décalé, à réserver de nouveau
        $suivant = $this->postJson("/api/voyages/{$d['voyage_id']}/departs", ['date_depart' => now()->addDays(50)->toDateString()])->assertCreated()->json();
        $this->assertSame(['date_depart' => $d['date_depart'], 'nombre' => 1], $suivant['reprise']['precedent']);
        $this->postJson("/api/departs/{$suivant['id']}/prestations/reprendre", ['source' => 'precedent'])->assertCreated()->assertJsonPath('ajoutees', 1);
        $n = $this->getJson("/api/departs/{$suivant['id']}")->json('prestations.0');
        $this->assertSame(['a_reserver', null, now()->addDays(50)->toDateString(), '06:30'], [$n['statut'], $n['numero_confirmation'], $n['date_debut'], $n['heure']]);
        $this->assertEquals(90000, $n['cout']);
        $this->assertSame(1, Depense::withoutGlobalScopes()->where('depart_id', $suivant['id'])->count());
        $this->postJson("/api/departs/{$suivant['id']}/prestations/reprendre", ['source' => 'precedent'])->assertJsonPath('ajoutees', 0);

        // Départ supprimé : ses coûts prévus disparaissent
        $this->deleteJson("/api/departs/{$suivant['id']}")->assertOk();
        $this->assertSame(0, Depense::withoutGlobalScopes()->where('depart_id', $suivant['id'])->count());
    }

    #[Test]
    public function an_accepted_quotation_gives_its_services_to_book(): void
    {
        $c = $this->postJson('/api/cotations', ['titre' => 'Sine Saloum', 'client_id' => $this->client->id, 'pax_payants' => 2,
            'date_debut' => now()->addDays(10)->toDateString(), 'date_fin' => now()->addDays(12)->toDateString(),
            'programme' => [['titre' => 'Arrivée à Toubacouta', 'texte' => 'Installation'], ['titre' => 'Îles', 'texte' => 'Pirogue']],
            'lignes' => [
                ['categorie' => 'Hébergement', 'prestation' => 'Lodge des Palétuviers', 'type' => 'chambre', 'capacite' => 2, 'quantite' => 2, 'cout_unitaire' => 40000, 'fournisseur' => 'Réceptif Saloum', 'unite' => 'nuit'],
                ['categorie' => 'Excursion', 'prestation' => 'Tour en pirogue', 'type' => 'fixe', 'quantite' => 1, 'cout_unitaire' => 30000],
            ]])->assertCreated()->json();
        $i = $this->postJson("/api/cotations/{$c['id']}/convertir")->assertCreated()->json('inscription');
        $ins = Inscription::withoutGlobalScopes()->find($i['id']);
        $d = $this->getJson("/api/departs/{$ins->depart_id}")->assertOk()->json();

        $this->assertSame(['Lodge des Palétuviers', 'Tour en pirogue'], array_column($d['prestations'], 'libelle'));
        $this->assertSame('a_reserver', $d['prestations'][0]['statut']);
        $this->assertSame('Réceptif Saloum', $d['prestations'][0]['fournisseur_nom']);
        $this->assertSame('2 nuits, chambre double', $d['prestations'][0]['detail']);
        $this->assertEquals([80000, 30000], array_column($d['prestations'], 'cout'));
        $this->assertSame(0, $d['reprise']['couts'], 'Les coûts de la cotation sont ceux des prestations.');
        $this->assertSame('Arrivée à Toubacouta', $this->getJson("/api/voyages/{$d['voyage_id']}")->json('programme.0.titre'));

        // Inscription annulée : plus rien à payer ni à réserver
        $this->postJson("/api/inscriptions/{$ins->id}/annuler", ['motif' => 'Test'])->assertOk();
        $this->assertSame(0, Depense::withoutGlobalScopes()->where('depart_id', $ins->depart_id)->count());
        Tenant::set($this->agence->id, false);
        $this->assertSame([], Rappels::tout()['prestations']);
    }

    #[Test]
    public function travellers_show_missing_names_and_passports(): void
    {
        $d = $this->depart(['categorie' => 'Oumrah', 'nom' => 'Oumrah de février']);
        $this->assertTrue($d['voyage']['passeport_requis'], 'Un pèlerinage demande le passeport sans rien cocher.');
        $this->client->forceFill(['passeport_numero' => 'A0001', 'passeport_expiration' => now()->addYears(3)->toDateString()])->saveQuietly();
        $this->inscrire($d, 5, ['voyageurs' => [
            ['nom' => 'Sarr', 'prenom' => 'Fatou'],
            ['nom' => 'Sarr', 'prenom' => 'Awa', 'passeport_numero' => 'A0002', 'passeport_expiration' => now()->addMonths(3)->toDateString(), 'nationalite' => 'Sénégalaise'],
            ['nom' => 'Sarr', 'prenom' => 'Modou', 'passeport_numero' => 'A0003'],
            ['nom' => 'Sarr', 'prenom' => 'Ndeye'],
        ]]);
        $r = $this->getJson("/api/departs/{$d['id']}")->assertOk();
        $g = $r->json('voyageurs.0');
        $this->assertSame([5, 1], [$g['attendus'], $g['manquants']]);
        // Fatou est la cliente : son passeport est déjà sur sa fiche
        $this->assertSame(['valide', 'trop_court', 'a_verifier', 'manquant'], array_column($g['voyageurs'], 'passeport'));
        $this->assertStringNotContainsString('A0002', $r->getContent(), "Le numéro de passeport n'est pas envoyé à cet écran.");

        Tenant::set($this->agence->id, false);
        $this->assertSame(['Awa Sarr'], array_column(Rappels::tout()['passeports'], 'personne'));
        Tenant::reset();
        $this->actingAs($this->agent, 'sanctum');
        $this->assertStringStartsWith('%PDF', $this->get("/api/departs/{$d['id']}/participants")->assertOk()->getContent());

        // Excursion sans passeport : rien n'est réclamé, et la liste ne le montre pas
        $e = $this->depart(['categorie' => 'Excursion']);
        $this->inscrire($e, 1, ['voyageurs' => [['nom' => 'Diop', 'prenom' => 'Ali', 'passeport_numero' => 'Z9']]]);
        $this->assertNull($this->getJson("/api/departs/{$e['id']}")->json('voyageurs.0.voyageurs.0.passeport'));
        Tenant::set($this->agence->id, false);
        $depart = VoyageDepart::with('voyage')->find($e['id']);
        $texte = $this->vue('participants', ['depart' => $depart] + \App\Services\VoyageursDepart::participants($depart));
        $this->assertStringContainsString('Diop', $texte);
        $this->assertStringNotContainsString('Z9', $texte);
    }

    #[Test]
    public function the_next_instalment_of_each_client_is_shown(): void
    {
        $d = $this->depart([], ['plan_paiement' => [['pourcentage' => 50, 'quand' => 'inscription'], ['pourcentage' => 50, 'quand' => 'avant_depart', 'jours' => 5]]]);
        $this->inscrire($d, 2, ['acompte' => ['montant' => 150000, 'mode_paiement' => 'especes']]);
        $e = $this->getJson("/api/departs/{$d['id']}")->json('inscriptions.0.prochaine_echeance');
        $this->assertSame([now()->addDays(15)->toDateString(), false], [$e['date'], $e['en_retard']]);
        $this->assertEquals(150000, $e['montant']);
    }

    #[Test]
    public function a_voucher_is_issued_once_the_service_is_booked(): void
    {
        $d = $this->depart();
        $this->inscrire($d, 2, ['voyageurs' => [['nom' => 'Sarr', 'prenom' => 'Fatou'], ['nom' => 'Sarr', 'prenom' => 'Awa']]]);
        $p = $this->prestation($d, ['cout' => 240000, 'fournisseur_nom' => 'Centrale Discount', 'remarques' => 'Arrivée tardive']);
        $this->getJson("/api/prestations/{$p['id']}/bon")->assertNotFound();
        $this->postJson("/api/prestations/{$p['id']}/bon", ['destinataire' => 'Hôtel Kadiandoumagne'])->assertStatus(422)->assertJsonValidationErrors('statut');

        $this->putJson("/api/prestations/{$p['id']}", ['statut' => 'reservee', 'numero_confirmation' => 'KAD-88'])->assertOk();
        $n = $this->postJson("/api/prestations/{$p['id']}/bon", ['destinataire' => 'Hôtel  Kadiandoumagne'])->assertOk()->json('bon_numero');
        $this->assertSame($this->agence->ref_prefix . '-BON-' . now()->format('ymd') . '-001', $n);
        $this->postJson("/api/prestations/{$p['id']}/bon", ['destinataire' => 'Hôtel Kadiandoumagne'])->assertJsonPath('bon_numero', $n);
        $q = $this->prestation($d, ['statut' => 'reservee']);
        $this->postJson("/api/prestations/{$q['id']}/bon")->assertJsonPath('bon_numero', substr($n, 0, -1) . '2');
        $this->assertStringStartsWith('%PDF', $this->get("/api/prestations/{$p['id']}/bon")->assertOk()->getContent());

        Tenant::set($this->agence->id, false);
        $texte = $this->vue('bon', ['b' => Carnet::bonPrestation(DepartPrestation::find($p['id']))]);
        foreach ([$n, 'Hôtel Kadiandoumagne', 'KAD-88', 'Fatou Sarr', 'Awa Sarr', 'Arrivée tardive'] as $attendu) {
            $this->assertStringContainsString($attendu, $texte);
        }
        foreach (['240', 'Centrale Discount', 'FCFA'] as $interdit) {
            $this->assertStringNotContainsString($interdit, $texte, "Le bon ne montre pas « {$interdit} ».");
        }
    }

    #[Test]
    public function the_travel_booklet_shows_only_what_is_booked_and_follows_changes(): void
    {
        $d = $this->depart(['inclus' => "- Transport\n- Guide", 'infos_pratiques' => 'Prévoir un anti-moustique', 'programme' => [
            ['titre' => 'Route vers Ziguinchor', 'texte' => 'Départ à 6 h'], ['titre' => '', 'texte' => ''], ['titre' => 'Île de Carabane', 'texte' => ''], ['titre' => '', 'texte' => ''],
        ]], ['rendez_vous' => 'Place de la Nation', 'contact_sur_place' => 'Lamine, 77 000 00 00', 'notes' => 'Marge serrée']);
        $this->assertCount(3, $this->getJson("/api/voyages/{$d['voyage_id']}")->json('programme'), 'Le jour libre du milieu garde sa place, le dernier vide disparaît.');
        $i = $this->inscrire($d, 2, ['voyageurs' => [['nom' => 'Sarr', 'prenom' => 'Awa', 'passeport_numero' => 'A0002']]]);
        $hotel = $this->prestation($d, ['libelle' => 'Hôtel Kadiandoumagne', 'statut' => 'reservee', 'numero_confirmation' => 'KAD-88', 'cout' => 240000, 'fournisseur_nom' => 'Centrale Discount']);
        $guide = $this->prestation($d, ['categorie' => 'Guide', 'libelle' => 'Guide francophone']);
        $this->prestation($d, ['categorie' => 'Logistique', 'libelle' => 'Tentes du staff', 'statut' => 'reservee']);
        $autreClient = Client::withoutGlobalScopes()->create(['agency_id' => $this->agence->id, 'nom' => 'Fall', 'prenom' => 'Omar']);
        $autre = $this->inscrire($d, 1, ['client_id' => $autreClient->id]);
        $this->prestation($d, ['libelle' => 'Suite privée de Omar', 'statut' => 'reservee', 'inscription_id' => $autre['id']]);

        $etat = $this->getJson("/api/inscriptions/{$i['id']}")->json('carnet');
        $this->assertSame(['reservees' => 1, 'a_reserver' => ['Guide francophone']], $etat);
        $this->assertStringStartsWith('%PDF', $this->get("/api/inscriptions/{$i['id']}/carnet")->assertOk()->getContent());

        $carnet = function () use ($i) {
            Tenant::set($this->agence->id, false);

            return $this->vue('carnet', ['k' => Carnet::pourInscription(Inscription::find($i['id']))]);
        };
        $texte = $carnet();
        foreach (['Casamance', 'Awa Sarr', 'Place de la Nation', 'Lamine, 77 000 00 00', 'Hôtel Kadiandoumagne', 'KAD-88', 'Route vers Ziguinchor', 'Journée libre', 'Île de Carabane',
            'Transport', 'Prévoir un anti-moustique', now()->addDays(22)->locale('fr')->isoFormat('D MMMM YYYY')] as $attendu) {
            $this->assertStringContainsString($attendu, $texte);
        }
        foreach (['240', 'FCFA', '150 000', 'Centrale Discount', 'A0002', 'Marge serrée', 'Guide francophone', 'Tentes du staff', 'Suite privée', 'Omar'] as $interdit) {
            $this->assertStringNotContainsString($interdit, $texte, "Le carnet ne montre pas « {$interdit} ».");
        }

        // Le guide est réservé et l'hôtel change de numéro : le carnet suit, sans rien refaire
        Tenant::reset();
        $this->putJson("/api/prestations/{$guide['id']}", ['statut' => 'reservee'])->assertOk();
        $this->putJson("/api/prestations/{$hotel['id']}", ['numero_confirmation' => 'KAD-99'])->assertOk();
        $texte = $carnet();
        $this->assertStringContainsString('Guide francophone', $texte);
        $this->assertStringContainsString('KAD-99', $texte);
        $this->assertStringNotContainsString('KAD-88', $texte);

        // Départ annulé : plus de carnet
        Tenant::reset();
        $this->postJson("/api/departs/{$d['id']}/annuler")->assertOk();
        $this->getJson("/api/inscriptions/{$i['id']}/carnet")->assertStatus(422);
    }

    #[Test]
    public function a_confirmed_hotel_has_its_voucher_and_a_dossier_its_booklet(): void
    {
        Tenant::set($this->agence->id, false);
        $r = Reservation::create(['agency_id' => $this->agence->id, 'client_id' => $this->client->id, 'type' => 'hotel', 'statut' => Reservation::STATUT_EN_ATTENTE,
            'reference' => 'HOT-' . Str::random(6), 'montant_total' => 180000, 'montant_sous_total' => 180000, 'nombre_personnes' => 1]);
        $r->hotelDetails()->create(['etablissement' => 'Hôtel Lamantin', 'ville' => 'Saly', 'date_arrivee' => now()->addDays(8)->toDateString(),
            'date_depart' => now()->addDays(10)->toDateString(), 'nb_chambres' => 2, 'numero_confirmation' => 'LAM-7']);
        Tenant::reset();
        $this->getJson("/api/reservations/{$r->id}/bon")->assertStatus(422);
        Reservation::withoutGlobalScopes()->whereKey($r->id)->update(['statut' => Reservation::STATUT_CONFIRME]);
        $this->assertStringStartsWith('%PDF', $this->get("/api/reservations/{$r->id}/bon")->assertOk()->getContent());

        $i = $this->inscrire($this->depart(), 1);
        $dossier = $this->postJson('/api/dossiers', ['client_id' => $this->client->id, 'titre' => 'Vacances', 'elements' => [['type' => 'reservation', 'id' => $r->id], ['type' => 'inscription', 'id' => $i['id']]]])
            ->assertCreated()->json('id');
        $this->assertStringStartsWith('%PDF', $this->get("/api/dossiers/{$dossier}/carnet")->assertOk()->getContent());
        Tenant::set($this->agence->id, false);
        $texte = $this->vue('carnet', ['k' => Carnet::pourDossier(\App\Models\Dossier::find($dossier))]);
        foreach (['Vacances', 'Hôtel Lamantin', 'LAM-7', '2 chambres, Saly', 'Casamance', 'Fatou Sarr'] as $attendu) {
            $this->assertStringContainsString($attendu, $texte);
        }
        $this->assertStringNotContainsString('180', $texte);

        // Les trois documents partent aussi par e-mail
        Tenant::reset();
        Mail::fake();
        $this->postJson("/api/clients/{$this->client->id}/email", ['sujet' => 'Votre voyage', 'message' => 'Bonjour', 'pieces' => [
            ['type' => 'carnet', 'id' => $i['id']], ['type' => 'carnet_dossier', 'id' => $dossier], ['type' => 'bon_reservation', 'id' => $r->id],
        ]])->assertOk();
        Mail::assertSent(\App\Mail\MessageClientMail::class, 1);
    }

    #[Test]
    public function unbooked_services_and_ending_options_are_reminded(): void
    {
        $rappels = function () {
            Tenant::set($this->agence->id, false);
            $r = Rappels::tout()['prestations'];
            Tenant::reset();

            return $r;
        };
        $d = $this->depart();
        $p = $this->prestation($d);
        $this->assertSame([], $rappels(), 'Sans inscrit, rien ne presse.');
        $this->inscrire($d, 1);
        $r = $rappels();
        $this->assertSame([1, 1, null, "/departs/{$d['id']}?onglet=prestations"], [$r[0]['nombre'], $r[0]['total'], $r[0]['option'], $r[0]['url']]);

        // Un départ lointain n'est rappelé que pour son option qui se termine
        $loin = $this->depart(['nom' => 'Loin'], ['date_depart' => now()->addDays(120)->toDateString(), 'date_retour' => null]);
        $o = $this->prestation($loin, ['statut' => 'option', 'option_jusqu_au' => now()->addDays(10)->toDateString()]);
        $this->assertCount(1, $rappels());
        $this->putJson("/api/prestations/{$o['id']}", ['option_jusqu_au' => now()->subDay()->toDateString()])->assertOk();
        $r = $rappels();
        $this->assertCount(2, $r);
        $this->assertTrue($r[1]['option_passee']);
        $this->getJson('/api/rappels')->assertOk()->assertJsonCount(2, 'rappels.prestations');

        foreach ([$p, $o] as $x) {
            $this->putJson("/api/prestations/{$x['id']}", ['statut' => 'reservee'])->assertOk();
        }
        $this->assertSame([], $rappels());
    }

    #[Test]
    public function a_service_for_one_client_follows_his_registration(): void
    {
        $d = $this->depart();
        $i = $this->inscrire($d, 1);
        $autre = $this->depart(['nom' => 'Autre']);
        $this->postJson("/api/departs/{$autre['id']}/prestations", ['categorie' => 'Transfert', 'libelle' => 'Accueil', 'inscription_id' => $i['id']])->assertStatus(422);
        $p = $this->prestation($d, ['categorie' => 'Transfert', 'libelle' => 'Accueil VIP', 'inscription_id' => $i['id'], 'cout' => 20000]);
        $this->assertSame('Fatou Sarr', $p['inscription']['client']);
        $this->postJson("/api/inscriptions/{$i['id']}/deplacer", ['depart_id' => $autre['id']])->assertOk();
        $this->assertSame([$autre['id'], $autre['id']], [
            DepartPrestation::withoutGlobalScopes()->find($p['id'])->depart_id, Depense::withoutGlobalScopes()->where('libelle', 'Accueil VIP')->where('agency_id', $this->agence->id)->sole()->depart_id,
        ]);
        // Annulée : elle ne compte plus dans ce qu'il reste à réserver
        $this->postJson("/api/inscriptions/{$i['id']}/annuler")->assertOk();
        $this->assertSame(0, collect($this->getJson('/api/departs')->json('data'))->firstWhere('id', $autre['id'])['production']['total']);
    }

    #[Test]
    public function agencies_never_see_each_others_production(): void
    {
        $d = $this->depart();
        $i = $this->inscrire($d, 1);
        $p = $this->prestation($d, ['statut' => 'reservee']);
        $this->postJson("/api/prestations/{$p['id']}/bon")->assertOk();
        [, $intrus] = $this->agence();
        Tenant::reset();
        $this->actingAs($intrus, 'sanctum');
        $this->putJson("/api/prestations/{$p['id']}", ['statut' => 'option'])->assertNotFound();
        $this->deleteJson("/api/prestations/{$p['id']}")->assertNotFound();
        foreach (["prestations/{$p['id']}/bon", "inscriptions/{$i['id']}/carnet", "departs/{$d['id']}/participants"] as $url) {
            $this->getJson("/api/{$url}")->assertNotFound();
        }
        $this->postJson("/api/departs/{$d['id']}/prestations", ['categorie' => 'Guide', 'libelle' => 'X'])->assertNotFound();
        $this->postJson("/api/departs/{$d['id']}/prestations/reprendre", ['source' => 'precedent'])->assertNotFound();
    }

    #[Test]
    public function a_cancelled_departure_takes_no_new_service(): void
    {
        $d = $this->depart();
        $this->postJson("/api/departs/{$d['id']}/annuler")->assertOk();
        $this->postJson("/api/departs/{$d['id']}/prestations", ['categorie' => 'Guide', 'libelle' => 'Guide'])->assertStatus(422);
        $this->expectException(ValidationException::class);
        Tenant::set($this->agence->id, false);
        \App\Services\PrestationsDepart::reprendre(VoyageDepart::find($d['id']), 'couts');
    }
}
