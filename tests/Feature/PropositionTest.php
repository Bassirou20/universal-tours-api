<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Cotation;
use App\Models\CotationReponse;
use App\Models\Notification;
use App\Models\Tache;
use App\Models\User;
use App\Models\Voyage;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Proposition en ligne (lien, accord, question), versions d'un devis et programmes repris. */
class PropositionTest extends TestCase
{
    private Agency $agence;
    private User $patron;
    private User $agent;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        [$this->agence, $this->patron, $this->agent, $this->client] = $this->agence();
        $this->actingAs($this->agent, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(): array
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $a = Agency::create(['name' => 'Proposition ' . Str::random(4), 'slug' => 'proposition-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $u = fn (string $role, string $nom) => User::create(['agency_id' => $a->id, 'nom' => $nom, 'prenom' => 'Test', 'role' => $role, 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password')]);
        $patron = $u(User::ROLE_OWNER, 'Patron');
        $agent = $u(User::ROLE_AGENT, 'Agent');
        Tenant::set($a->id, false);
        $c = Client::create(['nom' => 'Sarr', 'prenom' => 'Fatou', 'telephone' => '770000001']);
        Tenant::reset();

        return [$a, $patron, $agent, $c];
    }

    private function cotation(array $o = []): array
    {
        return $this->postJson('/api/cotations', $o + [
            'titre' => 'Circuit Saloum', 'client_id' => $this->client->id, 'pax_payants' => 2, 'destination' => 'Sine Saloum',
            'date_debut' => now()->addDays(40)->toDateString(), 'date_fin' => now()->addDays(43)->toDateString(),
            'gain_mode' => 'pct', 'marge_pct' => 25, 'arrondi' => 0, 'taux_eur' => 0, 'notes' => 'Marge à négocier', 'inclus' => "- Hôtel\nGuide",
            'programme' => [['titre' => 'Arrivée à Saly', 'texte' => 'Nuit à l\'hôtel'], ['titre' => 'Pirogue à Toubacouta', 'texte' => '']],
            'lignes' => [
                ['prestation' => 'Nuit secrète', 'fournisseur' => 'Fournisseur caché', 'type' => 'variable', 'cout_unitaire' => 20000, 'quantite' => 3, 'unite' => 'nuit'],
                ['prestation' => 'Bus', 'type' => 'fixe', 'cout_unitaire' => 40000],
            ],
        ])->assertCreated()->json();
    }

    /** Le lien tel que le client le reçoit. */
    private function token(int $id): string
    {
        $url = $this->postJson("/api/cotations/{$id}/lien")->assertCreated()->json('url');

        return Str::afterLast($url, '/');
    }

    private function enClient(): void
    {
        $this->app['auth']->forgetGuards();
        Tenant::reset();
    }

    private function enAgent(?User $u = null): void
    {
        Tenant::reset();
        $this->actingAs($u ?? $this->agent, 'sanctum');
    }

    #[Test]
    public function each_day_can_show_a_few_photos(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $envoyer = fn () => $this->post('/api/programme-photos', ['photo' => \Illuminate\Http\UploadedFile::fake()->image('goree.jpg', 1800, 1200)], ['Accept' => 'application/json'])
            ->assertCreated()->json('nom');
        [$a, $b, $horsProgramme] = [$envoyer(), $envoyer(), $envoyer()];
        $this->get("/api/programme-photos/{$a}?vignette=1")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->post('/api/programme-photos', ['photo' => \Illuminate\Http\UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->postJson('/api/cotations', ['titre' => 'x', 'pax_payants' => 1, 'programme' => [['titre' => 'x', 'photos' => ['../../.env']]]])->assertStatus(422);

        // Un nom inventé n'est pas gardé ; un jour sans texte mais avec des photos l'est
        $faux = str_repeat('a', 32) . '.jpg';
        $c = $this->cotation(['statut' => 'envoyee', 'programme' => [['titre' => 'Gorée', 'texte' => '', 'photos' => [$a, $faux]], ['titre' => '', 'texte' => '', 'photos' => [$b]]]]);
        $this->assertSame([['titre' => 'Gorée', 'texte' => '', 'photos' => [$a]], ['titre' => '', 'texte' => '', 'photos' => [$b]]],
            Cotation::withoutGlobalScopes()->find($c['id'])->programme);

        // Le voyage aussi ; le dernier jour vide disparaît
        $v = $this->postJson('/api/voyages', ['categorie' => 'Excursion', 'nom' => 'Gorée', 'tarifs' => [['libelle' => 'Adulte', 'prix' => 15000, 'personnes' => 1]],
            'programme' => [['titre' => 'Gorée', 'texte' => '', 'photos' => [$a]], ['titre' => '', 'texte' => '']]])->assertCreated()->json();
        $this->assertSame([['titre' => 'Gorée', 'texte' => '', 'photos' => [$a]]], Voyage::withoutGlobalScopes()->find($v['id'])->programme);

        // Le client voit les photos de son programme, et seulement celles-là
        $token = $this->token($c['id']);
        $this->enClient();
        $this->getJson("/api/proposition/{$token}")->assertOk()->assertJsonPath('programme.0.photos', [$a])->assertJsonPath('programme.1.photos', [$b]);
        $this->get("/api/proposition/{$token}/photos/{$a}")->assertOk();
        $this->get("/api/proposition/{$token}/photos/{$horsProgramme}")->assertNotFound();
        $this->get("/api/proposition/{$token}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Une autre agence ne les voit pas
        [, , $autre] = $this->agence();
        $this->enAgent($autre);
        $this->get("/api/programme-photos/{$a}")->assertNotFound();
    }

    #[Test]
    public function the_client_reads_the_offer_without_any_internal_figure(): void
    {
        $c = $this->cotation(['statut' => 'envoyee']);
        $prix = (float) $c['prix_total'];
        $token = $this->token($c['id']);
        $this->assertSame($token, $this->token($c['id'])); // toujours le même lien

        $this->enClient();
        $r = $this->getJson("/api/proposition/{$token}")->assertOk()
            ->assertJsonPath('titre', 'Circuit Saloum')->assertJsonPath('duree', '4 jours, 3 nuits')
            ->assertJsonPath('voyageurs', '2 voyageurs')->assertJsonPath('etat', 'ouverte')->assertJsonPath('inclus', ['Hôtel', 'Guide'])
            ->assertJsonPath('programme.1.titre', 'Pirogue à Toubacouta')->assertJsonCount(1, 'prix')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertEquals($prix, $r->json('prix.0.total'));
        foreach (['secr', 'cach', 'gocier', 'marge', 'cout_', 'benefice', 'prix_par_pax', 'fournisseur'] as $interdit) {
            $this->assertStringNotContainsStringIgnoringCase($interdit, $r->getContent());
        }
        $this->get("/api/proposition/{$token}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("/api/proposition/{$token}/photo")->assertNotFound();

        // L'aperçu de l'agence ne compte pas comme une ouverture
        $this->getJson("/api/proposition/{$token}?apercu=1")->assertOk();
        $this->enAgent();
        $this->getJson("/api/cotations/{$c['id']}")->assertOk()->assertJsonPath('lien.ouvertures', 1)->assertJsonMissingPath('lien.token_chiffre');
    }

    #[Test]
    public function the_client_accepts_and_the_agency_is_told(): void
    {
        $c = $this->cotation(['statut' => 'envoyee']);
        $prix = (float) $c['prix_total'];
        $token = $this->token($c['id']);
        $this->enClient();
        $corps = ['nom' => 'Fatou Sarr', 'montant' => $prix, 'accord' => true];

        $this->postJson("/api/proposition/{$token}/accepter", ['accord' => false] + $corps)->assertStatus(422);
        $this->postJson("/api/proposition/{$token}/accepter", ['nom' => ''] + $corps)->assertStatus(422);
        // Le prix affiché au client n'est plus le bon : il doit relire
        $this->postJson("/api/proposition/{$token}/accepter", ['montant' => $prix - 5000] + $corps)->assertStatus(409);
        $r = $this->postJson("/api/proposition/{$token}/accepter", $corps)->assertSuccessful()->assertJsonPath('etat', 'acceptee')->assertJsonPath('accord.nom', 'Fatou Sarr');
        $this->assertEquals($prix, $r->json('accord.montant'));
        $this->postJson("/api/proposition/{$token}/accepter", $corps)->assertStatus(422); // une seule fois

        $this->assertSame(1, CotationReponse::withoutGlobalScopes()->where('cotation_id', $c['id'])->count());
        $this->assertSame('acceptee', Cotation::withoutGlobalScopes()->find($c['id'])->statut);
        $this->assertSame(2, Notification::where('agency_id', $this->agence->id)->where('type', 'proposition_acceptee')->count()); // patron et agent

        // La relance n'a plus d'objet ; l'inscription est à créer, par celui qui suit la cotation
        $taches = Tache::withoutGlobalScopes()->whereNull('deleted_at')->where('agency_id', $this->agence->id)->whereNull('fait_le')->get();
        $this->assertSame(['cotation_acceptee'], $taches->pluck('auto_type')->all());
        $this->assertSame($this->agent->id, $taches[0]->assigne_a);

        $this->enAgent();
        $this->getJson("/api/cotations/{$c['id']}")->assertOk()->assertJsonPath('reponses.0.type', 'accord');
        $n = Notification::where('user_id', $this->agent->id)->where('type', 'proposition_acceptee')->first();
        $this->getJson("/api/notifications/{$n->id}")->assertOk()->assertJsonPath('contexte.etat.tone', 'amber');

        $this->postJson("/api/cotations/{$c['id']}/convertir")->assertCreated();
        $fait = Tache::withoutGlobalScopes()->where('agency_id', $this->agence->id)->where('auto_type', 'cotation_acceptee')->first();
        $this->assertNotNull($fait->fait_le);
        $this->assertSame($this->agent->id, $fait->fait_par);
    }

    #[Test]
    public function the_client_chooses_one_of_the_options(): void
    {
        $c = $this->cotation(['statut' => 'envoyee', 'formules' => [['cle' => 'a', 'nom' => 'Confort'], ['cle' => 'b', 'nom' => 'Prestige']], 'marge_pct' => 0,
            'lignes' => [['prestation' => 'Hôtel 3', 'type' => 'fixe', 'cout_unitaire' => 100000, 'formule' => 'a'], ['prestation' => 'Hôtel 5', 'type' => 'fixe', 'cout_unitaire' => 180000, 'formule' => 'b']]]);
        $token = $this->token($c['id']);
        $this->enClient();
        $r = $this->getJson("/api/proposition/{$token}")->assertOk()->assertJsonPath('prix.1.nom', 'Prestige');
        $this->assertEquals(180000, $r->json('prix.1.total'));
        $this->postJson("/api/proposition/{$token}/accepter", ['nom' => 'Fatou', 'montant' => 180000, 'accord' => true])->assertStatus(422); // laquelle ?
        $this->postJson("/api/proposition/{$token}/accepter", ['nom' => 'Fatou', 'montant' => 180000, 'accord' => true, 'formule' => 'b'])
            ->assertSuccessful()->assertJsonPath('accord.formule', 'Prestige');
        $apres = Cotation::withoutGlobalScopes()->find($c['id']);
        $this->assertSame('b', $apres->formule_choisie);
        $this->assertEquals(180000, $apres->prix_total);
    }

    #[Test]
    public function a_question_creates_a_task_and_an_expired_price_cannot_be_accepted(): void
    {
        $c = $this->cotation(['statut' => 'envoyee', 'valide_jusqu_au' => now()->subDay()->toDateString()]);
        $token = $this->token($c['id']);
        $this->enClient();
        $this->getJson("/api/proposition/{$token}")->assertOk()->assertJsonPath('etat', 'expiree');
        $this->postJson("/api/proposition/{$token}/accepter", ['nom' => 'Fatou', 'montant' => $c['prix_total'], 'accord' => true])->assertStatus(422);
        $this->postJson("/api/proposition/{$token}/questions", ['message' => ''])->assertStatus(422);
        $this->postJson("/api/proposition/{$token}/questions", ['message' => 'Peut-on partir un jour plus tard ?'])->assertSuccessful()->assertJsonCount(1, 'questions');

        $t = Tache::withoutGlobalScopes()->where('agency_id', $this->agence->id)->where('auto_type', 'cotation_question')->sole();
        $this->assertStringContainsString('Fatou Sarr', $t->titre);
        $this->assertStringContainsString('Peut-on partir un jour plus tard ?', (string) $t->note);
        $this->assertSame(now()->toDateString(), $t->echeance->toDateString());
    }

    #[Test]
    public function a_draft_a_replaced_or_a_foreign_link_does_not_open(): void
    {
        $c = $this->cotation();
        $token = $this->token($c['id']);
        $this->enClient();
        $this->getJson("/api/proposition/{$token}")->assertStatus(410)->assertJsonPath('code', 'brouillon');
        $this->getJson("/api/proposition/{$token}?apercu=1")->assertOk()->assertJsonPath('etat', 'brouillon');
        $this->postJson("/api/proposition/{$token}/accepter?apercu=1", ['nom' => 'Fatou', 'montant' => $c['prix_total'], 'accord' => true])->assertStatus(422);
        $this->getJson('/api/proposition/' . str_repeat('a', 43))->assertNotFound();

        $this->enAgent();
        $this->putJson("/api/cotations/{$c['id']}", ['statut' => 'envoyee'])->assertOk();
        $nouveau = Str::afterLast($this->postJson("/api/cotations/{$c['id']}/lien", ['nouveau' => true])->json('url'), '/');
        $this->enClient();
        $this->getJson("/api/proposition/{$token}")->assertNotFound();
        $this->getJson("/api/proposition/{$nouveau}")->assertOk();

        [, , $autre] = $this->agence();
        $this->enAgent($autre);
        $this->postJson("/api/cotations/{$c['id']}/lien")->assertNotFound();

        $this->enAgent($this->patron);
        $this->deleteJson("/api/cotations/{$c['id']}")->assertSuccessful();
        $this->enClient();
        $this->getJson("/api/proposition/{$nouveau}")->assertStatus(410);
    }

    #[Test]
    public function another_version_is_repriced_with_its_dates_and_travellers(): void
    {
        $c = $this->cotation(['lignes' => [
            ['prestation' => 'Hôtel', 'type' => 'variable', 'cout_unitaire' => 20000, 'quantite' => 3, 'unite' => 'nuit'],
            ['prestation' => 'Guide', 'type' => 'fixe', 'cout_unitaire' => 10000, 'quantite' => 4, 'unite' => 'jour'],
            ['prestation' => 'Une nuit au campement', 'type' => 'variable', 'cout_unitaire' => 5000, 'quantite' => 1, 'unite' => 'nuit'],
        ], 'marge_pct' => 0]);
        $this->assertEquals(2 * 60000 + 40000 + 2 * 5000, $c['prix_total']);

        $v = $this->postJson("/api/cotations/{$c['id']}/dupliquer", ['pax_payants' => 4, 'date_debut' => now()->addDays(60)->toDateString(), 'date_fin' => now()->addDays(65)->toDateString()])->assertCreated()->json();
        $this->assertSame([5.0, 6.0, 1.0], array_map(fn ($l) => (float) $l['quantite'], $v['lignes'])); // 5 nuits, 6 jours ; la nuit seule ne bouge pas
        $this->assertEquals(4 * 100000 + 60000 + 4 * 5000, $v['prix_total']);
        $this->assertSame($c['id'], $v['origine_id']);
        $this->assertSame([$c['id']], array_column($v['versions'], 'id'));

        $w = $this->postJson("/api/cotations/{$v['id']}/dupliquer")->assertCreated()->json();
        $this->assertSame($c['id'], $w['origine_id']); // toutes rattachées à la première
        $this->getJson("/api/cotations/{$c['id']}")->assertOk()->assertJsonCount(2, 'versions');

        Tenant::set($this->agence->id, false);
        $awa = Client::create(['nom' => 'Diop', 'prenom' => 'Awa']);
        Tenant::reset();
        $this->postJson("/api/cotations/{$c['id']}/dupliquer", ['client_id' => $awa->id])->assertCreated()->assertJsonPath('origine_id', null)->assertJsonCount(0, 'versions');
        $this->postJson("/api/cotations/{$c['id']}/dupliquer", ['date_debut' => '2027-02-10', 'date_fin' => '2027-02-01'])->assertStatus(422);
    }

    #[Test]
    public function written_days_are_found_again_without_accents(): void
    {
        $c = $this->cotation();
        $this->postJson("/api/cotations/{$c['id']}/dupliquer")->assertCreated(); // même programme : proposé une fois
        Tenant::set($this->agence->id, false);
        Voyage::create(['nom' => 'Sénégal oriental', 'categorie' => 'Circuit', 'programme' => [['titre' => 'Forêt de Dindéfélo', 'texte' => 'Cascade']], 'inclus' => 'Guide', 'actif' => true]);
        Voyage::create(['nom' => 'Sans programme', 'categorie' => 'Circuit', 'actif' => true]);
        Tenant::reset();

        $this->getJson('/api/cotations/programmes')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/cotations/programmes?q=dindefelo%20foret')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.source', 'voyage')->assertJsonPath('data.0.jours.0.titre', 'Forêt de Dindéfélo')->assertJsonPath('data.0.inclus', 'Guide');
        $this->getJson('/api/cotations/programmes?q=toubacouta')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.source', 'cotation');

        [, , $autre] = $this->agence();
        $this->enAgent($autre);
        $this->getJson('/api/cotations/programmes')->assertOk()->assertJsonCount(0, 'data');
    }
}
