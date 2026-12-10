<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\User;
use App\Services\GoogleIdentite;
use App\Support\Tenant;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Connexion et inscription avec Google : le jeton est signé ici avec une clé
 * RSA de test, et les « clés publiques de Google » sont simulées (Http::fake).
 */
class ConnexionGoogleTest extends TestCase
{
    private const CLIENT = 'client-essai.apps.googleusercontent.com';

    /** @var \OpenSSLAsymmetricKey */
    private $cle;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['services.google.client_id' => self::CLIENT, 'cache.default' => 'array']);

        $this->cle = self::nouvelleCle();
        $rsa = openssl_pkey_get_details($this->cle)['rsa'];
        Http::fake([
            GoogleIdentite::CERTS_URL => Http::response(['keys' => [[
                'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'cle-1',
                'n' => self::b64($rsa['n']), 'e' => self::b64($rsa['e']),
            ]]], 200, ['Cache-Control' => 'public, max-age=21600']),
        ]);
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    /** Paire de clés RSA de test (sous Windows, PHP a besoin du chemin de son openssl.cnf). */
    private static function nouvelleCle()
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $conf = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
        if (! getenv('OPENSSL_CONF') && is_file($conf)) {
            $options['config'] = $conf;
        }

        return openssl_pkey_new($options);
    }

    private static function b64(string $brut): string
    {
        return rtrim(strtr(base64_encode($brut), '+/', '-_'), '=');
    }

    /** Jeton d'identité signé comme Google le ferait. */
    private function jeton(array $champs = [], array $entete = [], $cle = null): string
    {
        $charge = array_merge([
            'iss' => 'https://accounts.google.com',
            'aud' => self::CLIENT,
            'sub' => '1098' . random_int(100000, 999999),
            'email' => 'awa.' . Str::lower(Str::random(8)) . '@gmail.com',
            'email_verified' => true,
            'given_name' => 'Awa',
            'family_name' => 'Ndiaye',
            'iat' => time() - 10,
            'exp' => time() + 3600,
        ], $champs);
        $h = self::b64(json_encode(array_merge(['alg' => 'RS256', 'kid' => 'cle-1', 'typ' => 'JWT'], $entete)));
        $p = self::b64(json_encode($charge));
        openssl_sign("$h.$p", $signature, $cle ?? $this->cle, OPENSSL_ALGO_SHA256);

        return "$h.$p." . self::b64($signature);
    }

    private function agence(): Agency
    {
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());

        return Agency::create(['name' => 'G', 'slug' => 'g-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
    }

    private function compte(array $attributs = []): User
    {
        return User::create(array_merge([
            'agency_id' => $this->agence()->id, 'nom' => 'Ndiaye', 'prenom' => 'Awa', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'awa.' . Str::lower(Str::random(8)) . '@gmail.com', 'password' => Hash::make('MotDePasse1'),
        ], $attributs));
    }

    #[Test]
    public function un_compte_existant_se_connecte_et_se_relie_a_google(): void
    {
        $u = $this->compte();
        $this->assertNull($u->email_verified_at);

        $r = $this->postJson('/api/auth/google', ['credential' => $this->jeton(['email' => strtoupper($u->email), 'sub' => 'g-123'])])
            ->assertOk()->assertJsonPath('user.id', $u->id);
        $this->assertNotEmpty($r->json('token'));
        $this->assertArrayNotHasKey('google_id', $r->json('user'));

        $u->refresh();
        $this->assertSame('g-123', $u->google_id);
        $this->assertNotNull($u->email_verified_at);

        // Ensuite, c'est l'identifiant Google qui retrouve le compte, même si l'email Google change
        $this->postJson('/api/auth/google', ['credential' => $this->jeton(['email' => 'autre@gmail.com', 'sub' => 'g-123'])])
            ->assertOk()->assertJsonPath('user.id', $u->id);
    }

    #[Test]
    public function une_adresse_inconnue_ne_cree_rien_et_renvoie_le_profil(): void
    {
        $avant = User::count();
        $this->postJson('/api/auth/google', ['credential' => $this->jeton(['email' => 'nouvelle@gmail.com', 'given_name' => 'Moussa', 'family_name' => 'Sarr'])])
            ->assertOk()
            ->assertJsonPath('nouveau', true)
            ->assertJsonPath('profil.email', 'nouvelle@gmail.com')
            ->assertJsonPath('profil.prenom', 'Moussa')
            ->assertJsonMissingPath('token');
        $this->assertSame($avant, User::count());
    }

    #[Test]
    public function un_jeton_douteux_est_refuse(): void
    {
        $u = $this->compte();
        $autreCle = self::nouvelleCle();
        $mauvais = [
            'signé par une autre clé' => $this->jeton(['email' => $u->email], [], $autreCle),
            'autre application' => $this->jeton(['email' => $u->email, 'aud' => 'autre.apps.googleusercontent.com']),
            'autre émetteur' => $this->jeton(['email' => $u->email, 'iss' => 'https://exemple.com']),
            'expiré' => $this->jeton(['email' => $u->email, 'exp' => time() - 600]),
            'email non confirmé' => $this->jeton(['email' => $u->email, 'email_verified' => false]),
            'algorithme imposé' => $this->jeton(['email' => $u->email], ['alg' => 'HS256']),
            'clé inconnue' => $this->jeton(['email' => $u->email], ['kid' => 'inconnue']),
            'pas un jeton' => 'abc.def',
        ];
        foreach ($mauvais as $cas => $jeton) {
            $this->postJson('/api/auth/google', ['credential' => $jeton])->assertStatus(401, $cas);
        }
        // Jeton non signé (alg « none »)
        $h = self::b64(json_encode(['alg' => 'none', 'kid' => 'cle-1']));
        $p = self::b64(json_encode(['iss' => 'accounts.google.com', 'aud' => self::CLIENT, 'sub' => 'x', 'email' => $u->email, 'email_verified' => true, 'exp' => time() + 600]));
        $this->postJson('/api/auth/google', ['credential' => "$h.$p."])->assertStatus(401);

        $this->assertNull($u->fresh()->google_id);
        $this->assertSame(0, $u->tokens()->count());
    }

    #[Test]
    public function un_compte_relie_a_un_autre_google_ou_desactive_reste_ferme(): void
    {
        $relie = $this->compte();
        $relie->forceFill(['google_id' => 'g-premier'])->save();
        $this->postJson('/api/auth/google', ['credential' => $this->jeton(['email' => $relie->email, 'sub' => 'g-second'])])->assertStatus(409);

        $inactif = $this->compte(['actif' => false]);
        $this->postJson('/api/auth/google', ['credential' => $this->jeton(['email' => $inactif->email])])->assertStatus(403);
        $this->assertSame(0, $inactif->tokens()->count());
    }

    #[Test]
    public function sans_identifiant_google_configure_la_connexion_est_fermee(): void
    {
        config(['services.google.client_id' => null]);
        $this->postJson('/api/auth/google', ['credential' => $this->jeton()])->assertStatus(503);
        $this->postJson('/api/signup/google', ['credential' => $this->jeton(), 'agency_name' => 'X Voyages', 'terms_accepted' => true])->assertStatus(503);
    }

    #[Test]
    public function les_cles_de_google_sont_gardees_en_cache(): void
    {
        $u = $this->compte();
        $this->postJson('/api/auth/google', ['credential' => $this->jeton(['email' => $u->email])])->assertOk();
        $this->postJson('/api/auth/google', ['credential' => $this->jeton(['email' => $u->email, 'sub' => $u->fresh()->google_id])])->assertOk();
        Http::assertSentCount(1);

        // Une clé inconnue recharge les clés une fois, pas à chaque essai
        $this->postJson('/api/auth/google', ['credential' => $this->jeton([], ['kid' => 'k2'])])->assertStatus(401);
        $this->postJson('/api/auth/google', ['credential' => $this->jeton([], ['kid' => 'k3'])])->assertStatus(401);
        Http::assertSentCount(2);
    }

    #[Test]
    public function l_inscription_avec_google_cree_l_agence_et_un_compte_confirme(): void
    {
        $email = 'fatou.' . Str::lower(Str::random(8)) . '@gmail.com';
        $r = $this->postJson('/api/signup/google', [
            'credential' => $this->jeton(['email' => $email, 'sub' => 'g-fatou', 'given_name' => 'Fatou', 'family_name' => 'Diop']),
            'agency_name' => 'Teranga Voyages ' . Str::random(4),
            'phone' => '+221 77 000 00 00',
            'terms_accepted' => true,
        ])->assertCreated();

        $this->assertNotEmpty($r->json('token'));
        $u = User::where('email', $email)->firstOrFail();
        $this->assertSame('g-fatou', $u->google_id);
        $this->assertNotNull($u->email_verified_at);
        $this->assertSame(['Fatou', 'Diop', User::ROLE_OWNER], [$u->prenom, $u->nom, $u->role]);
        $this->assertSame($u->id, $u->agency->owner_id);
        $this->assertArrayNotHasKey('google_id', $r->json('user'));

        // Le même compte Google ne crée pas une deuxième agence
        $this->postJson('/api/signup/google', [
            'credential' => $this->jeton(['email' => $email, 'sub' => 'g-fatou']),
            'agency_name' => 'Doublon Voyages', 'terms_accepted' => true,
        ])->assertStatus(409)->assertJsonPath('compte_existant', true);

        // Puis la connexion avec Google ouvre ce compte
        $this->postJson('/api/auth/google', ['credential' => $this->jeton(['email' => $email, 'sub' => 'g-fatou'])])
            ->assertOk()->assertJsonPath('user.id', $u->id);
    }

    #[Test]
    public function l_inscription_avec_google_demande_le_nom_s_il_manque(): void
    {
        $jeton = $this->jeton(['given_name' => 'Ibrahima', 'family_name' => null]);
        $base = ['credential' => $jeton, 'agency_name' => 'Sahel Tours ' . Str::random(4), 'terms_accepted' => true];

        $this->postJson('/api/signup/google', $base)->assertStatus(422)->assertJsonValidationErrors(['owner_nom']);
        $this->postJson('/api/signup/google', $base + ['owner_nom' => 'Fall'])->assertCreated();

        // Les conditions d'utilisation restent obligatoires
        $this->postJson('/api/signup/google', ['credential' => $this->jeton(), 'agency_name' => 'Y Voyages'])
            ->assertStatus(422)->assertJsonValidationErrors(['terms_accepted']);
    }
}
