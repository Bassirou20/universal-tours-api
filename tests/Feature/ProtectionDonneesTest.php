<?php

namespace Tests\Feature;

use App\Mail\AlerteSecuriteMail;
use App\Mail\ConfirmationAdresseMail;
use App\Models\ActivityLog;
use App\Models\Agency;
use App\Models\Client;
use App\Models\User;
use App\Services\ChiffrerDonnees;
use App\Support\Coffre;
use App\Support\Csv;
use App\Support\FichiersPrives;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Accès aux comptes et protection des données personnelles. */
class ProtectionDonneesTest extends TestCase
{
    private User $owner;
    private User $agent;
    private const MDP = 'BonMotDePasse1';

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Mail::fake();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $a = Agency::create(['name' => 'Prot', 'slug' => 'prot-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'plan' => Agency::PLAN_PREMIUM, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $mk = fn (string $role) => User::create(['agency_id' => $a->id, 'nom' => ucfirst($role), 'prenom' => 'T', 'role' => $role, 'actif' => true,
            'email' => $role . '-' . Str::lower(Str::random(8)) . '@test.local', 'password' => Hash::make(self::MDP), 'email_verified_at' => now()]);
        $this->owner = $mk(User::ROLE_OWNER);
        $this->agent = $mk(User::ROLE_AGENT);
    }

    protected function tearDown(): void
    {
        foreach ([$this->owner, $this->agent] as $u) {
            foreach (['connexion:' . $u->email, 'double:' . $u->id, 'confirmation:' . $u->id] as $cle) {
                RateLimiter::clear($cle);
            }
        }
        RateLimiter::clear('connexion-ip:127.0.0.1');
        Tenant::reset();
        parent::tearDown();
    }

    private function connecter(User $u, array $entetes = []): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/login', ['email' => $u->email, 'password' => self::MDP], $entetes);
    }

    private function avec(string $jeton): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => "Bearer {$jeton}"];
    }

    // ── Comptes ─────────────────────────────────────────────────────────────

    #[Test]
    public function a_deactivated_member_is_out_at_once(): void
    {
        $j = $this->connecter($this->agent)->assertOk()->json('token');
        $o = $this->connecter($this->owner)->json('token');
        $this->getJson('/api/me', $this->avec($j))->assertOk();
        $this->deleteJson("/api/users/{$this->agent->id}", [], $this->avec($o))->assertOk();
        $this->getJson('/api/me', $this->avec($j))->assertStatus(401);

        // Même si la base est modifiée à la main, une connexion restée ouverte ne sert plus
        $this->agent->refresh()->forceFill(['actif' => 1])->save();
        $j2 = $this->connecter($this->agent)->json('token');
        DB::table('users')->where('id', $this->agent->id)->update(['actif' => 0]);
        $this->getJson('/api/me', $this->avec($j2))->assertStatus(401);
    }

    #[Test]
    public function a_password_replaced_by_the_owner_closes_open_sessions(): void
    {
        $j = $this->connecter($this->agent)->json('token');
        $o = $this->connecter($this->owner)->json('token');
        $this->putJson("/api/users/{$this->agent->id}", ['password' => 'court1'], $this->avec($o))->assertStatus(422);
        $this->putJson("/api/users/{$this->agent->id}", ['password' => 'AutreMotDePasse2'], $this->avec($o))->assertOk();
        $this->getJson('/api/me', $this->avec($j))->assertStatus(401);
    }

    #[Test]
    public function changing_the_email_needs_the_password_and_warns_the_old_address(): void
    {
        $ancienne = $this->agent->email;
        $neuve = 'neuf-' . Str::lower(Str::random(8)) . '@test.local';
        $h = fn () => $this->avec($this->connecter($this->agent->fresh())->json('token'));
        $this->putJson('/api/profile', ['email' => $neuve], $h())->assertStatus(422)->assertJsonPath('code', 'mot_de_passe_requis');
        $this->putJson('/api/profile', ['email' => $neuve, 'current_password' => 'faux'], $h())->assertStatus(422);
        $this->assertSame($ancienne, $this->agent->fresh()->email);
        // Le reste du profil ne demande rien
        $this->putJson('/api/profile', ['prenom' => 'Awa', 'email' => strtoupper($ancienne)], $h())->assertOk();

        $this->putJson('/api/profile', ['email' => $neuve, 'current_password' => self::MDP], $h())->assertOk()->assertJsonPath('email_a_confirmer', true);
        $u = $this->agent->fresh();
        $this->assertSame($neuve, $u->email);
        $this->assertNull($u->email_verified_at);
        Mail::assertSent(AlerteSecuriteMail::class, fn ($m) => $m->hasTo(strtoupper($ancienne)) || $m->hasTo($ancienne));
        Mail::assertSent(ConfirmationAdresseMail::class, fn ($m) => $m->hasTo($neuve));

        // Le lien de confirmation ne marche plus au bout d'une semaine
        $u->forceFill(['email_verification_envoye_le' => now()->subDays(8)])->save();
        $this->getJson('/api/verify-email/' . $u->email_verification_token)->assertStatus(404);
        $u->forceFill(['email_verification_envoye_le' => now()])->save();
        $this->getJson('/api/verify-email/' . $u->email_verification_token)->assertOk();
    }

    #[Test]
    public function passwords_follow_one_rule_and_a_temporary_one_opens_nothing_else(): void
    {
        $h = $this->avec($this->connecter($this->agent)->json('token'));
        foreach (['abc123' => 'au moins 8', '12345678' => 'une lettre', 'abcdefgh' => 'un chiffre'] as $mdp => $dit) {
            $r = $this->postJson('/api/password/change', ['current_password' => self::MDP, 'password' => (string) $mdp, 'password_confirmation' => (string) $mdp], $h)->assertStatus(422);
            $this->assertStringContainsString($dit, $r->json('errors.password.0'));
        }
        $temp = $this->postJson("/api/users/{$this->agent->id}/reset-password", [], $this->avec($this->connecter($this->owner)->json('token')))->assertOk()->json('temp_password');
        $this->assertMatchesRegularExpression('/^[a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4}$/', $temp);
        $this->app['auth']->forgetGuards();
        $h = $this->avec($this->postJson('/api/login', ['email' => $this->agent->email, 'password' => $temp])->assertOk()->json('token'));
        $this->getJson('/api/me', $h)->assertOk();
        $this->getJson('/api/clients', $h)->assertStatus(403)->assertJsonPath('code', 'mot_de_passe_provisoire');
        $this->postJson('/api/password/change', ['current_password' => $temp, 'password' => 'MonChoix2026', 'password_confirmation' => 'MonChoix2026'], $h)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/clients', $h)->assertOk();
    }

    #[Test]
    public function a_refused_password_is_written_down_and_a_new_device_is_announced(): void
    {
        $this->connecter($this->agent, ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/140'])->assertOk();
        $this->connecter($this->agent, ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/141'])->assertOk();
        Mail::assertNotSent(AlerteSecuriteMail::class);
        $this->connecter($this->agent, ['User-Agent' => 'Mozilla/5.0 (Linux; Android 15) Chrome/140 Mobile'])->assertOk();
        Mail::assertSent(AlerteSecuriteMail::class, fn ($m) => $m->hasTo($this->agent->email) && str_contains($m->fait, 'Chrome sur Android'));

        $this->postJson('/api/login', ['email' => $this->agent->email, 'password' => 'faux'])->assertStatus(401);
        $this->assertTrue(ActivityLog::withoutGlobalScopes()->where('user_id', $this->agent->id)->where('action', 'login_echec')->exists());
    }

    // ── Double vérification ─────────────────────────────────────────────────

    #[Test]
    public function two_step_login_asks_for_a_code_that_works_once(): void
    {
        $g = new Google2FA();
        $h = $this->avec($this->connecter($this->owner)->json('token'));
        $this->postJson('/api/double-verification', ['current_password' => 'faux'], $h)->assertStatus(422);
        $r = $this->postJson('/api/double-verification', ['current_password' => self::MDP], $h)->assertOk();
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $r->json('qr'));
        $secret = str_replace(' ', '', $r->json('cle'));
        // Rien n'est demandé tant que le premier code n'est pas confirmé
        $this->assertNotNull($this->connecter($this->owner)->json('token'));
        $this->postJson('/api/double-verification/confirmer', ['code' => '000000'], $h)->assertStatus(422);
        $codes = $this->postJson('/api/double-verification/confirmer', ['code' => $g->oathTotp($secret, $g->getTimestamp() - 1)], $h)->assertOk()->json('codes');
        $this->assertCount(8, $codes);
        $this->getJson('/api/me', $h)->assertJsonPath('double_verification', true)->assertJsonMissingPath('double_secret')->assertJsonMissingPath('double_codes');
        $this->assertStringNotContainsString($secret, (string) DB::table('users')->where('id', $this->owner->id)->value('double_secret'));

        $r = $this->connecter($this->owner)->assertOk()->assertJsonPath('double', true)->assertJsonMissingPath('token');
        $defi = $r->json('defi');
        $this->postJson('/api/login/double', ['defi' => $defi, 'code' => '123456'])->assertStatus(422);
        $code = $g->oathTotp($secret, $g->getTimestamp());
        $this->assertNotEmpty($this->postJson('/api/login/double', ['defi' => $defi, 'code' => $code])->assertOk()->json('token'));
        $this->postJson('/api/login/double', ['defi' => $defi, 'code' => $code])->assertStatus(422);

        // Téléphone perdu : un code de secours, une seule fois
        $this->postJson('/api/login/double', ['defi' => $defi, 'code' => strtoupper($codes[0])])->assertOk();
        $this->postJson('/api/login/double', ['defi' => $defi, 'code' => $codes[0]])->assertStatus(422);
        $this->assertCount(7, $this->owner->fresh()->double_codes);

        // Le défi expire, et un faux ne passe pas
        $this->travel(11)->minutes();
        $this->postJson('/api/login/double', ['defi' => $defi, 'code' => $codes[1]])->assertStatus(410);
        $this->postJson('/api/login/double', ['defi' => 'nimporte', 'code' => $codes[1]])->assertStatus(410);
        $this->travelBack();
    }

    #[Test]
    public function only_the_right_people_remove_the_two_step_login(): void
    {
        foreach ([$this->agent, $this->owner] as $u) {
            $u->forceFill(['double_secret' => (new Google2FA())->generateSecretKey(32), 'double_active_le' => now()])->save();
        }
        $this->actingAs($this->agent, 'sanctum')->deleteJson("/api/users/{$this->owner->id}/double-verification")->assertStatus(403);
        $this->deleteJson('/api/double-verification', ['current_password' => 'faux'])->assertStatus(422);
        $this->actingAs($this->owner, 'sanctum')->deleteJson("/api/users/{$this->agent->id}/double-verification")->assertNoContent();
        $this->assertNull($this->agent->fresh()->double_secret);
        $this->deleteJson('/api/double-verification', ['current_password' => self::MDP])->assertNoContent();
        $this->assertNull($this->owner->fresh()->double_secret);
        Mail::assertSent(AlerteSecuriteMail::class, 2);
    }

    // ── Cookie de connexion ─────────────────────────────────────────────────

    #[Test]
    public function on_the_same_domain_the_session_lives_in_a_protected_cookie(): void
    {
        config(['app.url' => 'https://api.exemple.test']);
        $site = ['HTTP_ORIGIN' => 'https://exemple.test', 'HTTP_X_HIRONDA' => '1', 'HTTP_ACCEPT' => 'application/json'];
        $url = 'https://api.exemple.test/api/';
        $r = $this->call('POST', $url . 'login', ['email' => $this->agent->email, 'password' => self::MDP], [], [], $site)->assertOk()->assertJsonPath('cookie', true)->assertJsonPath('token', null);
        $c = collect($r->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === '__Host-hironda');
        $this->assertTrue($c->isHttpOnly() && $c->isSecure() && $c->getSameSite() === 'strict' && $c->getDomain() === null);

        $avec = function (array $serveur) use ($url, $c) {
            $this->app['auth']->forgetGuards();

            return $this->call('GET', $url . 'me', [], ['__Host-hironda' => $c->getValue()], [], $serveur);
        };
        $avec($site)->assertOk()->assertJsonPath('id', $this->agent->id);
        // Sans l'en-tête du site, ou depuis un autre site, le cookie ne vaut rien
        $avec(['HTTP_ACCEPT' => 'application/json'])->assertStatus(401);
        $avec(['HTTP_ORIGIN' => 'https://pirate.test'] + $site)->assertStatus(401);
        $avec(['HTTP_ORIGIN' => 'https://pas-exemple.test'] + $site)->assertStatus(401);

        // Un autre domaine (ancienne adresse du site) garde le jeton habituel, sans cookie
        $r = $this->call('POST', $url . 'login', ['email' => $this->agent->email, 'password' => self::MDP], [], [], ['HTTP_ORIGIN' => 'https://ancien.site'] + $site);
        $this->assertNotEmpty($r->json('token'));
        $this->assertEmpty($r->headers->getCookies());
    }

    // ── Données chiffrées ───────────────────────────────────────────────────

    #[Test]
    public function passport_numbers_are_encrypted_but_still_found(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $c = $this->postJson('/api/clients', ['nom' => 'Sarr', 'prenom' => 'Awa', 'telephone' => '77 000 00 01', 'passeport_numero' => 'A01234567'])->assertSuccessful();
        $c->assertJsonPath('passeport_numero', 'A01234567')->assertJsonMissingPath('passeport_index');
        $ligne = DB::table('clients')->where('id', $c->json('id'))->first();
        $this->assertStringNotContainsString('01234567', $ligne->passeport_numero);
        $this->assertTrue(Coffre::estFermee($ligne->passeport_numero));
        $this->assertSame($ligne->passeport_index, Coffre::empreinte('a 0123-4567'));

        // Enregistrer la même fiche ne la marque pas comme modifiée ; le journal ne recopie pas le numéro
        $m = Client::findOrFail($c->json('id'));
        $m->fill(['passeport_numero' => 'A01234567']);
        $this->assertFalse($m->isDirty());
        $this->putJson("/api/clients/{$m->id}", ['nom' => 'Sarr', 'passeport_numero' => 'B76543210'])->assertOk()->assertJsonPath('passeport_numero', 'B76543210');
        $j = ActivityLog::where('model_type', 'Client')->where('model_id', $m->id)->where('action', 'updated')->latest('id')->value('changes');
        $this->assertSame(['avant' => '•••••4567', 'apres' => '•••••3210'], $j['passeport_numero']);
        $this->assertArrayNotHasKey('passeport_index', $j);
    }

    #[Test]
    public function older_clear_values_still_read_and_get_encrypted(): void
    {
        $c = Client::create(['agency_id' => $this->owner->agency_id, 'nom' => 'Ancien']);
        DB::table('clients')->where('id', $c->id)->update(['passeport_numero' => 'C11122233', 'passeport_index' => null]);
        $l = ActivityLog::withoutGlobalScopes()->create(['agency_id' => $this->owner->agency_id, 'action' => 'updated', 'description' => 'x', 'changes' => ['passeport_numero' => ['avant' => null, 'apres' => 'C11122233']]]);
        $this->assertSame('C11122233', $c->fresh()->passeport_numero);
        $this->assertGreaterThanOrEqual(1, ChiffrerDonnees::enBase());
        $this->assertTrue(Coffre::estFermee(DB::table('clients')->where('id', $c->id)->value('passeport_numero')));
        $this->assertSame('C11122233', $c->fresh()->passeport_numero);
        $this->assertSame('•••••2233', $l->fresh()->changes['passeport_numero']['apres']);
        $this->assertSame(0, ChiffrerDonnees::enBase());
    }

    #[Test]
    public function client_files_are_unreadable_on_the_disk(): void
    {
        Storage::fake('local');
        $image = UploadedFile::fake()->image('passeport.jpg', 300, 200);
        $clair = file_get_contents($image->getRealPath());
        $chemin = FichiersPrives::enregistrer($image, 'visas/essai', 'local');
        $brut = Storage::disk('local')->get($chemin);
        $this->assertStringStartsWith(Coffre::MARQUE, $brut);
        $this->assertStringNotContainsString('JFIF', $brut);
        $r = FichiersPrives::reponse('local', $chemin, 'Pièce d’identité.jpg');
        $this->assertSame('image/jpeg', $r->headers->get('Content-Type'));
        ob_start();
        $r->sendContent();
        $this->assertSame($clair, ob_get_clean());

        // Un ancien fichier en clair s'ouvre toujours, puis se chiffre une seule fois
        Storage::disk('local')->put('visas/ancien.jpg', $clair);
        $this->assertSame($clair, stream_get_contents(FichiersPrives::ouvrir('local', 'visas/ancien.jpg')));
        $this->assertTrue(FichiersPrives::chiffrer('local', 'visas/ancien.jpg'));
        $this->assertFalse(FichiersPrives::chiffrer('local', 'visas/ancien.jpg'));
        $this->assertSame($clair, stream_get_contents(FichiersPrives::ouvrir('local', 'visas/ancien.jpg')));
        $this->assertCount(1, Storage::disk('local')->files('visas'));

        // Un fichier modifié est refusé, pas servi abîmé
        $brut[strlen($brut) - 1] = chr(ord($brut[strlen($brut) - 1]) ^ 1);
        Storage::disk('local')->put($chemin, $brut);
        $this->expectException(\RuntimeException::class);
        FichiersPrives::ouvrir('local', $chemin);
    }

    #[Test]
    public function big_files_survive_the_round_trip_and_a_cut_is_noticed(): void
    {
        foreach ([0, 1, 1048575, 1048576, 1048577, 2500000] as $taille) {
            $clair = $taille ? random_bytes($taille) : '';
            $a = fopen('php://temp', 'w+b'); fwrite($a, $clair); rewind($a);
            $b = fopen('php://temp', 'w+b'); Coffre::chiffrerFlux($a, $b); rewind($b);
            $c = fopen('php://temp', 'w+b'); Coffre::dechiffrerFlux($b, $c); rewind($c);
            $this->assertTrue($clair === stream_get_contents($c), "Taille {$taille}");
        }
        // Le dernier morceau manque : la pièce n'est pas servie incomplète
        rewind($b);
        $coupe = fopen('php://temp', 'w+b'); fwrite($coupe, stream_get_contents($b, 8 + 16 + 2 * (20 + 1048576))); rewind($coupe);
        $this->expectException(\RuntimeException::class);
        Coffre::dechiffrerFlux($coupe, fopen('php://temp', 'w+b'));
    }

    // ── Exports et routes ───────────────────────────────────────────────────

    #[Test]
    public function exports_are_recorded_and_carry_no_hidden_formula(): void
    {
        $this->assertSame("'=HYPERLINK(\"http://x\")", Csv::sur('=HYPERLINK("http://x")'));
        $this->assertSame("'@SUM(A1)", Csv::sur('@SUM(A1)'));
        $this->assertSame('+221 77 000 00 01', Csv::sur('+221 77 000 00 01'));
        $this->assertSame('-1 500,50', Csv::sur('-1 500,50'));

        $this->actingAs($this->owner, 'sanctum');
        Client::create(['agency_id' => $this->owner->agency_id, 'nom' => '=1+1', 'prenom' => 'Piège']);
        $f = $this->get('/api/clients/export')->assertOk()->getFile()->getPathname();
        $feuille = \PhpOffice\PhpSpreadsheet\IOFactory::load($f)->getActiveSheet();
        $piege = null;
        foreach ($feuille->getRowIterator() as $l) {
            foreach ($l->getCellIterator() as $c) {
                $piege = str_contains((string) $c->getValue(), '=1+1') ? $c : $piege;
            }
        }
        $this->assertNotNull($piege);
        $this->assertNotSame('f', $piege->getDataType());
        $this->assertTrue(ActivityLog::where('action', 'export')->where('description', 'like', '%liste des clients%')->exists());
    }

    /** Une route oubliée hors de l'agence montrerait les données de tout le monde. */
    #[Test]
    public function every_private_route_is_closed_and_locked_to_the_agency(): void
    {
        $publiques = ['login', 'login/double', 'auth/google', 'sante', 'password/forget', 'password/reset', 'access-requests', 'demo', 'demo/{token}', 'demo/{token}/video', 'signup', 'signup/google', 'signup/check-email', 'signup/check-prefix', 'verify-email/{token}',
            // Document envoyé sur WhatsApp : lien signé et limité dans le temps (DocumentPartageTest)
            'd/{jeton}'];
        $sansAgence = ['refresh', 'session/cookie'];
        $vues = 0;
        foreach (Route::getRoutes() as $r) {
            if (! str_starts_with($r->uri(), 'api/')) {
                continue;
            }
            $uri = substr($r->uri(), 4);
            $m = $r->gatherMiddleware();
            if (in_array($uri, $publiques, true) || str_starts_with($uri, 'billing/webhook') || array_intersect($m, ['lien.suivi', 'lien.proposition'])) {
                continue;
            }
            $vues++;
            $this->assertContains('auth:sanctum', $m, "{$uri} est ouverte à tous");
            if (! in_array($uri, $sansAgence, true)) {
                $this->assertContains('tenant', $m, "{$uri} n'est pas limitée à l'agence");
                $this->assertContains('mdp.definitif', $m, $uri);
            }
        }
        $this->assertGreaterThan(150, $vues);
    }
}
