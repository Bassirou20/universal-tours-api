<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** Connexion, durée des connexions, origines autorisées, logos et en-têtes. */
class SecuriteTest extends TestCase
{
    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $a = Agency::create(['name' => 'Sec', 'slug' => 'sec-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $this->u = User::create(['agency_id' => $a->id, 'nom' => 'S', 'prenom' => 'T', 'role' => 'owner', 'actif' => true, 'email' => Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('BonMotDePasse1')]);
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('connexion:' . $this->u->email);
        RateLimiter::clear('connexion-ip:127.0.0.1');
        Tenant::reset();
        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function guessing_a_password_is_stopped_after_five_tries(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => $this->u->email, 'password' => 'faux' . $i])->assertStatus(401);
        }
        $r = $this->postJson('/api/login', ['email' => $this->u->email, 'password' => 'BonMotDePasse1'])->assertStatus(429);
        $this->assertStringContainsString('Trop d', $r->json('message'));
        $this->assertGreaterThan(0, $r->json('retry_after'));
        RateLimiter::clear('connexion:' . $this->u->email);
        $this->postJson('/api/login', ['email' => strtoupper($this->u->email), 'password' => 'BonMotDePasse1'])->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_connection_ends_after_inactivity_or_its_lifetime(): void
    {
        $token = $this->postJson('/api/login', ['email' => $this->u->email, 'password' => 'BonMotDePasse1'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$token}"];
        $this->getJson('/api/me', $h)->assertOk();
        $pat = PersonalAccessToken::findToken($token);
        $this->assertNotNull($pat->expires_at, 'Une connexion a une fin.');

        $pat->forceFill(['last_used_at' => now()->subDays(15)])->save();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me', $h)->assertStatus(401);

        $pat->forceFill(['last_used_at' => now(), 'expires_at' => now()->subMinute()])->save();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me', $h)->assertStatus(401);

        // Renouveler remplace la connexion au lieu d'en ajouter une
        $t2 = $this->postJson('/api/login', ['email' => $this->u->email, 'password' => 'BonMotDePasse1'])->json('token');
        $this->app['auth']->forgetGuards();
        $t3 = $this->postJson('/api/refresh', [], ['Authorization' => "Bearer {$t2}"])->assertOk()->json('token');
        $this->assertNull(PersonalAccessToken::findToken($t2));
        $this->assertNotNull(PersonalAccessToken::findToken($t3));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function only_known_sites_may_call_the_api(): void
    {
        config(['cors.allowed_origins' => ['https://app.exemple.test']]);
        $ok = $this->call('OPTIONS', '/api/login', [], [], [], ['HTTP_ORIGIN' => 'https://app.exemple.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);
        $this->assertSame('https://app.exemple.test', $ok->headers->get('Access-Control-Allow-Origin'));
        // Permission gardée 2 heures par le navigateur : un appel ne part pas deux fois
        $this->assertSame('7200', $ok->headers->get('Access-Control-Max-Age'));
        $non = $this->call('OPTIONS', '/api/login', [], [], [], ['HTTP_ORIGIN' => 'https://pirate.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);
        // Le navigateur refuse : l'origine annoncée n'est pas celle du site appelant
        $this->assertNotSame('https://pirate.test', $non->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('*', $non->headers->get('Access-Control-Allow-Origin'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_logo_cannot_carry_a_script_and_answers_carry_safety_headers(): void
    {
        $this->actingAs($this->u, 'sanctum');
        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->post('/api/agency/me/logo', ['logo' => $svg], ['Accept' => 'application/json'])->assertStatus(422);
        $r = $this->getJson('/api/me')->assertOk();
        foreach (['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY'] as $k => $v) {
            $this->assertSame($v, $r->headers->get($k));
        }
        $this->assertNotNull($r->headers->get('Content-Security-Policy'));
    }
}
