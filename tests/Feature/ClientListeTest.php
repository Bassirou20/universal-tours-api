<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\ClientAvoir;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Liste des clients : recherche, filtres, import/export, doublons, fusion, identité. */
class ClientListeTest extends TestCase
{
    private Agency $agence;
    private User $owner;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        [$this->agence, $this->owner, $this->agent] = $this->agence();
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
        $a = Agency::create(['name' => 'Cli ' . Str::random(4), 'slug' => 'cli-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $mk = fn ($role) => User::create(['agency_id' => $a->id, 'nom' => $role, 'prenom' => 'T', 'role' => $role, 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password')]);

        return [$a, $mk(User::ROLE_OWNER), $mk(User::ROLE_AGENT)];
    }

    private function client(array $d = []): array
    {
        return $this->postJson('/api/clients', $d + ['nom' => 'Diop', 'prenom' => 'Awa'])->assertCreated()->json();
    }

    private function voyage(int $clientId, int $jours = 10, array $o = []): array
    {
        $v = $this->postJson('/api/voyages', ['categorie' => 'Excursion', 'nom' => 'Saloum', 'tarifs' => [['libelle' => 'Adulte', 'prix' => 15000, 'personnes' => 1]],
            'premier_depart' => ['date_depart' => now()->addDays($jours)->toDateString()]])->assertCreated()->json();

        return $this->postJson('/api/inscriptions', $o + ['depart_id' => $v['departs'][0]['id'], 'client_id' => $clientId,
            'lignes' => [['tarif_id' => $v['tarifs'][0]['id'], 'quantite' => 1]]])->assertCreated()->json();
    }

    private function noms(string $url): array
    {
        return collect($this->getJson($url)->assertOk()->json('data'))->pluck('prenom')->all();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function search_finds_full_names_and_phones_however_they_are_typed(): void
    {
        $this->client(['telephone' => '+221 77 123 45 67']);
        $this->client(['prenom' => 'Moussa', 'nom' => 'Fall']);
        foreach (['Awa Diop', 'diop awa', '771234567', '77 123 45 67', '00221771234567', 'awa'] as $q) {
            $this->assertSame(['Awa'], $this->noms('/api/clients?search=' . urlencode($q)), $q);
        }
        $this->assertSame([], $this->noms('/api/clients?search=' . urlencode('Awa Fall')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function page_size_sorting_filters_and_counters_are_exact(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->client(['prenom' => "P{$i}", 'nom' => "Nom{$i}", 'telephone' => "7700000{$i}0"]);
        }
        $doit = $this->client(['prenom' => 'Doit', 'nom' => 'Zz']);
        $this->voyage($doit['id'], 10);
        $loin = $this->client(['prenom' => 'Loin', 'nom' => 'Aa', 'telephone' => '781111111']);
        $this->voyage($loin['id'], 90, ['acompte' => ['montant' => 15000, 'mode_paiement' => 'wave']]);
        $vieux = $this->client(['prenom' => 'Vieux', 'nom' => 'Mm', 'telephone' => '782222222']);
        Client::withoutGlobalScopes()->whereKey($vieux['id'])->update(['created_at' => now()->subMonths(14)]);

        $r = $this->getJson('/api/clients?resume=1&per_page=50&tri=recent')->assertOk()->json();
        $this->assertCount(15, $r['data']);
        $this->assertSame('Loin', $r['data'][0]['prenom']);
        $this->assertSame(['doit' => 1, 'part_bientot' => 1, 'sans_tel' => 1, 'inactifs' => 1], $r['counts']);
        $this->assertSame([15, 14], [$r['tous'], $r['nouveaux_mois']]);
        $this->assertSame(['Doit'], $this->noms('/api/clients?resume=1&filtre=doit'));
        $this->assertSame(['Doit'], $this->noms('/api/clients?resume=1&filtre=part_bientot'));
        $this->assertSame(['Doit'], $this->noms('/api/clients?resume=1&filtre=sans_tel'));
        $this->assertSame(['Vieux'], $this->noms('/api/clients?resume=1&filtre=inactifs'));
        $this->assertSame(['Doit', 'Loin'], array_slice($this->noms('/api/clients?resume=1&tri=depart&per_page=50'), 0, 2));
        $this->assertSame('Doit', $this->noms('/api/clients?resume=1&tri=du')[0]);
        $l = $this->getJson('/api/clients?resume=1&filtre=doit')->json('data.0');
        $this->assertEquals([15000, now()->addDays(10)->toDateString(), 1], [$l['reste'], $l['prochain_depart'], $l['dossiers']]);

        // Le même départ dans la fiche, et le même reste
        $f = $this->getJson("/api/clients/{$doit['id']}/resume")->json();
        $this->assertSame(now()->addDays(10)->toDateString(), $f['prochain_depart']['date']);
        $this->assertSame('inscription', $f['prochain_depart']['kind']);
        $this->assertEquals(15000, $f['finances']['reste']);
        $this->postJson('/api/demandes-visa', ['client_id' => $vieux['id'], 'pays_destination' => 'France', 'date_voyage' => now()->addDays(5)->toDateString(), 'demandeurs' => [['nom' => 'X']]])->assertCreated();
        $this->assertSame('visa', $this->getJson("/api/clients/{$vieux['id']}/resume")->json('prochain_depart.kind'));
        $this->assertContains('Vieux', $this->noms('/api/clients?resume=1&filtre=part_bientot'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function export_works_and_import_belongs_to_the_agency_without_duplicates(): void
    {
        $this->client(['telephone' => '77 123 45 67']);
        $r = $this->get('/api/clients/export')->assertOk();
        $this->assertStringContainsString('spreadsheetml', $r->headers->get('content-type'));
        $this->get('/api/produits/export')->assertOk();

        $csv = "prenom,nom,email,telephone\nAwa,Diop,awa@x.test,+221771234567\nAwa,Sarr,,771234567\nNina,Ba,nina@x.test,\nSans,Contact,,\n,,x@y.test,1\nNina,Ba,NINA@x.test,785555555\n";
        $f = fn () => UploadedFile::fake()->createWithContent('clients.csv', $csv);
        $r = $this->post('/api/clients/import-excel', ['file' => $f()], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame([2, 2, 2], [$r['inserted'], $r['updated'], $r['errors_count']], json_encode($r));
        $clients = Client::withoutGlobalScopes()->where('agency_id', $this->agence->id)->get();
        $this->assertCount(3, $clients);
        $this->assertSame('awa@x.test', $clients->firstWhere('nom', 'Diop')->email, 'Complété, pas doublé.');
        $this->assertSame('77 123 45 67', $clients->firstWhere('nom', 'Diop')->telephone, 'Rien n\'est écrasé.');
        $this->post('/api/clients/import-excel', ['file' => $f()], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('inserted', 0);
        $this->assertSame(3, Client::withoutGlobalScopes()->where('agency_id', $this->agence->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function email_is_unique_inside_the_agency_only(): void
    {
        $c = $this->client(['email' => 'meme@x.test']);
        $this->postJson('/api/clients', ['nom' => 'Autre', 'email' => 'meme@x.test'])->assertStatus(422);
        $this->putJson("/api/clients/{$c['id']}", ['email' => 'meme@x.test'])->assertOk();
        [, $b] = $this->agence();
        $this->actingAs($b, 'sanctum');
        Tenant::reset();
        $this->client(['email' => 'meme@x.test']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function email_and_phone_are_checked_and_never_shared_between_two_clients(): void
    {
        $awa = $this->client(['email' => 'awa@x.test', 'telephone' => '+221 77 123 45 67 / 33 800 00 00']);
        $this->postJson('/api/clients', ['nom' => 'Autre', 'email' => 'AWA@X.TEST'])->assertStatus(422)
            ->assertJsonPath('errors.email.0', "Cette adresse e-mail est déjà celle d'un de vos clients.");
        foreach (['awa@x', 'awa@@x.test', 'awa@x..test'] as $faux) {
            $this->postJson('/api/clients', ['nom' => 'Autre', 'email' => $faux])->assertStatus(422)->assertJsonValidationErrors('email');
        }
        $this->postJson('/api/clients', ['nom' => 'Autre', 'telephone' => 'abc'])->assertStatus(422)
            ->assertJsonPath('errors.telephone.0', "Ce numéro de téléphone n'est pas valide. Écrivez seulement des chiffres. Exemple : +221 77 123 45 67.");

        // Depuis la fenêtre d'envoi d'un message non plus : rien ne part, la fiche ne change pas
        \Illuminate\Support\Facades\Mail::fake();
        $moussa = $this->client(['prenom' => 'Moussa', 'nom' => 'Fall']);
        $corps = ['sujet' => 'Bonjour', 'message' => 'Un message', 'email' => 'awa@x.test'];
        $this->postJson("/api/clients/{$moussa['id']}/email", $corps + ['enregistrer' => true])->assertStatus(422)->assertJsonValidationErrors('email');
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        $this->assertNull(Client::find($moussa['id'])->email);
        $this->postJson("/api/clients/{$moussa['id']}/email", $corps)->assertOk();
        $this->assertNull(Client::find($moussa['id'])->email);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function deletion_is_for_managers_and_never_with_files(): void
    {
        $c = $this->client();
        $avec = $this->client(['prenom' => 'Avec']);
        $this->voyage($avec['id']);
        $this->actingAs($this->agent, 'sanctum');
        $this->deleteJson("/api/clients/{$c['id']}")->assertStatus(403);
        $this->actingAs($this->owner, 'sanctum');
        $this->deleteJson("/api/clients/{$avec['id']}")->assertStatus(422);
        $this->deleteJson("/api/clients/{$c['id']}")->assertNoContent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function duplicates_are_announced_listed_merged_or_dismissed(): void
    {
        $a = $this->client(['telephone' => '77 123 45 67', 'notes' => 'Note A']);
        $this->getJson('/api/clients/verifier?telephone=' . urlencode('+221771234567') . '&nom=X')->assertOk()->assertJsonPath('0.id', $a['id'])->assertJsonPath('0.raison', 'telephone');
        $this->getJson("/api/clients/verifier?prenom=AWA&nom=DIOP&sauf={$a['id']}")->assertOk()->assertExactJson([]);
        $b = $this->client(['prenom' => 'awa', 'nom' => 'DIOP', 'email' => 'awa@x.test', 'telephone' => '+221 77 123 45 67', 'notes' => 'Note B']);
        $i = $this->voyage($b['id'], 10, ['acompte' => ['montant' => 5000, 'mode_paiement' => 'wave']]);
        foreach ([[$a['id'], 1000], [$b['id'], 2000]] as [$id, $m]) {
            $this->postJson('/api/avoirs', ['client_id' => $id, 'type' => 'depot', 'montant' => $m])->assertCreated();
        }
        $g = $this->getJson('/api/clients/doublons')->assertOk()->json();
        $this->assertCount(1, $g);
        $this->assertEqualsCanonicalizing([$a['id'], $b['id']], array_column($g[0]['clients'], 'id'));

        // Un agent ne fusionne pas ; une agence ne fusionne pas la fiche d'une autre
        $this->actingAs($this->agent, 'sanctum');
        $this->postJson("/api/clients/{$a['id']}/fusionner", ['absorber' => $b['id']])->assertStatus(403);
        [, $autre] = $this->agence();
        Tenant::reset();
        $this->actingAs($autre, 'sanctum');
        $x = $this->client();
        $this->postJson("/api/clients/{$x['id']}/fusionner", ['absorber' => $b['id']])->assertStatus(422);
        $this->postJson("/api/clients/{$a['id']}/fusionner", ['absorber' => $x['id']])->assertNotFound();
        Tenant::reset();

        $this->actingAs($this->owner, 'sanctum');
        $this->postJson("/api/clients/{$a['id']}/fusionner", ['absorber' => $a['id']])->assertStatus(422);
        $this->postJson("/api/clients/{$a['id']}/fusionner", ['absorber' => $b['id']])->assertOk()->assertJsonPath('dossiers', 2);
        $this->getJson("/api/clients/{$b['id']}")->assertNotFound();
        $c = $this->getJson("/api/clients/{$a['id']}")->assertOk()->json();
        $this->assertSame(['Awa', 'awa@x.test', '77 123 45 67'], [$c['prenom'], $c['email'], $c['telephone']]);
        $this->assertStringContainsString('Note B', $c['notes']);
        $r = $this->getJson("/api/clients/{$a['id']}/resume")->json();
        $this->assertEquals([10000, 5000, 3000], [$r['finances']['reste'], $r['finances']['encaisse'], $r['solde_avoir']]);
        $this->assertEquals(3000, ClientAvoir::withoutGlobalScopes()->where('client_id', $a['id'])->latest('id')->value('solde_apres'));
        $this->assertSame($a['id'], $this->getJson("/api/inscriptions/{$i['id']}")->json('client_id'));
        $this->assertSame([], $this->getJson('/api/clients/doublons')->json());

        // Une famille au même numéro : on le dit une fois
        $this->client(['prenom' => 'Omar', 'telephone' => '771234567']);
        $g = $this->getJson('/api/clients/doublons')->json();
        $this->assertCount(1, $g);
        $this->postJson('/api/clients/doublons/ignorer', ['cle' => $g[0]['cle']])->assertOk();
        $this->assertSame([], $this->getJson('/api/clients/doublons')->json());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function identity_is_typed_once(): void
    {
        $c = $this->client(['passeport_numero' => 'A123', 'passeport_expiration' => '2030-01-01', 'date_naissance' => '1990-05-04']);
        $d = $this->postJson('/api/demandes-visa', ['client_id' => $c['id'], 'pays_destination' => 'France', 'demandeurs' => [['prenom' => 'AWA', 'nom' => 'Diop'], ['prenom' => 'Omar', 'nom' => 'Diop']]])->assertCreated()->json();
        $this->assertSame('A123', $d['demandeurs'][0]['passeport_numero']);
        $this->assertSame('1990-05-04', substr($d['demandeurs'][0]['date_naissance'], 0, 10));
        $this->assertNull($d['demandeurs'][1]['passeport_numero'], 'Jamais sur quelqu\'un d\'autre.');

        // Et dans l'autre sens, sans écraser
        $e = $this->client(['prenom' => 'Nina', 'nom' => 'Ba', 'telephone' => '770000000']);
        $i = $this->voyage($e['id']);
        $this->putJson("/api/inscriptions/{$i['id']}", ['voyageurs' => [['prenom' => 'Nina', 'nom' => 'Ba', 'passeport_numero' => 'B9', 'telephone' => '789999999']]])->assertOk();
        $f = $this->getJson("/api/clients/{$e['id']}")->json();
        $this->assertSame(['B9', '770000000'], [$f['passeport_numero'], $f['telephone']]);
        $this->assertSame('B9', $this->getJson("/api/inscriptions/{$i['id']}")->json('client.passeport_numero'));
    }
}
