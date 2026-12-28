<?php

namespace Tests\Feature;

use App\Http\Middleware\TrustHosts;
use App\Models\AccesSupport;
use App\Models\Agency;
use App\Models\Client;
use App\Models\User;
use App\Support\ImageSure;
use App\Support\QuotaEmails;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Portes fermées : ce que ni un compte volé, ni un fichier piégé, ni une fausse agence ne doit pouvoir faire. */
class SecuriteTest extends TestCase
{
    private Agency $agence;
    private Agency $autre;
    private User $patron;
    private User $patronAutre;
    private User $sa;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Mail::fake();
        $this->agence = $this->agence();
        $this->autre = $this->agence();
        $this->patron = $this->membre($this->agence->id, User::ROLE_OWNER);
        $this->patronAutre = $this->membre($this->autre->id, User::ROLE_OWNER);
        $this->sa = $this->membre(null, User::ROLE_SUPER_ADMIN);
    }

    protected function tearDown(): void
    {
        RateLimiter::clear("emails-clients:{$this->agence->id}");
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(): Agency
    {
        do {
            $p = strtoupper(Str::random(3));
        } while (! ctype_alpha($p) || Agency::withTrashed()->where('ref_prefix', $p)->exists());

        return Agency::create(['name' => 'Sécurité ' . Str::random(4), 'slug' => 'securite-' . Str::lower(Str::random(8)), 'ref_prefix' => $p,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
    }

    private function membre(?int $agence, string $role): User
    {
        return User::create(['agency_id' => $agence, 'nom' => 'Test', 'prenom' => 'Sécurité', 'role' => $role, 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password'), 'email_verified_at' => now()]);
    }

    private function client(Agency $a): Client
    {
        Tenant::set($a->id, false);
        $c = Client::create(['nom' => 'Secret' . Str::random(6), 'prenom' => 'Cli', 'email' => Str::lower(Str::random(10)) . '@test.local']);
        Tenant::reset();

        return $c;
    }

    #[Test]
    public function a_super_admin_without_an_agency_only_opens_the_platform(): void
    {
        $client = $this->client($this->agence);
        $this->actingAs($this->sa, 'sanctum');

        // Toutes les adresses de lecture d'une agence, y compris celles qu'on ajoutera plus tard
        $permises = ['api/me', 'api/me/sessions', 'api/double-verification', 'api/notifications', 'api/notifications/unread-count', 'api/notifications/compteurs', 'api/activity-logs'];
        $vues = 0;
        foreach (Route::getRoutes() as $r) {
            if (! in_array('GET', $r->methods(), true) || ! in_array('tenant', $r->gatherMiddleware(), true)
                || str_contains($r->uri(), '{') || str_starts_with($r->uri(), 'api/super-admin/')) {
                continue;
            }
            $reponse = $this->getJson('/' . $r->uri());
            if (in_array($r->uri(), $permises, true)) {
                $this->assertSame(200, $reponse->status(), $r->uri());
            } else {
                $this->assertSame('agence_requise', $reponse->json('code'), $r->uri());
                $vues++;
            }
        }
        $this->assertGreaterThan(25, $vues);

        // Une fiche précise, en lecture comme en écriture
        $this->getJson("/api/clients/{$client->id}")->assertForbidden();
        $this->putJson("/api/clients/{$client->id}", ['nom' => 'Pirate'])->assertForbidden();
        $this->deleteJson("/api/clients/{$client->id}")->assertForbidden();
        $this->putJson("/api/users/{$this->patron->id}", ['nom' => 'Pirate'])->assertForbidden();
        $this->postJson("/api/users/{$this->patron->id}/reset-password")->assertForbidden();
        $this->assertDatabaseHas('clients', ['id' => $client->id, 'nom' => $client->nom, 'deleted_at' => null]);

        // La plateforme reste ouverte
        $this->getJson('/api/super-admin/stats')->assertOk();
        $this->getJson('/api/super-admin/agencies')->assertOk();
    }

    #[Test]
    public function the_support_inside_an_agency_only_sees_its_team(): void
    {
        AccesSupport::create(['agency_id' => $this->agence->id, 'demande_par' => $this->sa->id, 'motif' => 'Contrôle',
            'duree_heures' => 1, 'statut' => AccesSupport::ACCORDEE, 'expire_le' => now()->addHour()]);
        $this->actingAs($this->sa, 'sanctum')->withHeader('X-Agency-Id', (string) $this->agence->id);

        $ids = collect($this->getJson('/api/users?per_page=200')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($this->patron->id));
        $this->assertFalse($ids->contains($this->patronAutre->id));
        $this->assertStringNotContainsString($this->patronAutre->email, $this->get('/api/users/export')->assertOk()->streamedContent());

        $membre = $this->membre($this->autre->id, User::ROLE_AGENT);
        $this->getJson("/api/users/{$membre->id}")->assertNotFound();
        $this->getJson("/api/users/{$membre->id}/stats")->assertNotFound();
        $this->postJson("/api/users/{$membre->id}/reset-password")->assertNotFound();
        $this->deleteJson("/api/users/{$membre->id}")->assertNotFound();
        $this->deleteJson("/api/users/{$membre->id}/double-verification")->assertNotFound();
        $this->postJson('/api/users/bulk', ['action' => 'deactivate', 'ids' => [$membre->id]]);
        $this->assertTrue((bool) $membre->fresh()->actif);
    }

    #[Test]
    public function a_logo_never_keeps_the_extension_chosen_by_the_user(): void
    {
        Storage::fake('public');
        // Une vraie image, avec une page web cachée dedans et un nom de page web
        $image = imagecreatetruecolor(40, 40);
        ob_start();
        imagepng($image);
        $chemin = tempnam(sys_get_temp_dir(), 'logo');
        file_put_contents($chemin, ob_get_clean() . '<script>alert(1)</script>');
        // Un vrai envoi (et non UploadedFile::fake) : le type est lu dans le contenu, comme en ligne
        $fichier = new UploadedFile($chemin, 'logo.html', 'image/png', null, true);

        $url = $this->actingAs($this->patron, 'sanctum')->post('/api/agency/me/logo', ['logo' => $fichier], ['Accept' => 'application/json'])
            ->assertOk()->json('logo_url');
        $this->assertStringEndsWith('.png', $url);
        $this->assertCount(1, Storage::disk('public')->allFiles());
        @unlink($chemin);
    }

    #[Test]
    public function a_small_file_that_declares_a_huge_image_is_refused_before_decoding(): void
    {
        // En-tête PNG valide annonçant 30 000 × 30 000 pixels : 3,6 Go une fois décodé
        $ihdr = 'IHDR' . pack('NNCCCCC', 30000, 30000, 8, 6, 0, 0, 0);
        $bombe = "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr));
        $fichier = UploadedFile::fake()->createWithContent('photo.png', $bombe);

        try {
            ImageSure::ouvrir($fichier->getRealPath());
            $this->fail('Image acceptée');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('trop de pixels', $e->getMessage());
        }
        $this->actingAs($this->patron, 'sanctum')->postJson('/api/agency/me/cachet', ['cachet' => $fichier])
            ->assertStatus(422)->assertJsonValidationErrors('cachet');
        // Un fichier qui n'est pas une image
        $this->assertNull(ImageSure::ouvrir(UploadedFile::fake()->createWithContent('a.png', 'bonjour')->getRealPath()));
    }

    #[Test]
    public function an_agency_cannot_flood_people_with_emails(): void
    {
        $this->agence->forceFill(['plan' => Agency::PLAN_TRIAL, 'status' => Agency::STATUS_TRIAL, 'trial_ends_at' => now()->addDays(10)])->save();
        $client = $this->client($this->agence);
        $this->actingAs($this->patron, 'sanctum');
        $envoyer = fn () => $this->postJson("/api/clients/{$client->id}/email", ['sujet' => 'Bonjour', 'message' => 'Votre dossier est prêt.']);

        $envoyer()->assertOk();
        for ($i = 1; $i < QuotaEmails::ESSAI; $i++) {
            RateLimiter::hit("emails-clients:{$this->agence->id}", 86400);
        }
        $envoyer()->assertStatus(429)->assertJsonPath('code', 'quota_emails');
        // Une agence n'épuise pas la limite d'une autre
        $this->assertSame(0, (int) RateLimiter::attempts("emails-clients:{$this->autre->id}"));
    }

    #[Test]
    public function only_our_own_addresses_are_trusted(): void
    {
        config(['app.url' => 'https://api.hironda.com']);
        $motifs = array_filter((new TrustHosts($this->app))->hosts());
        $accepte = fn (string $h) => collect($motifs)->contains(fn ($m) => (bool) preg_match('{' . $m . '}i', $h));
        $this->assertTrue($accepte('api.hironda.com'));
        $this->assertTrue($accepte('universaltours-api.duckdns.org'));
        $this->assertFalse($accepte('evil.example'));
        $this->assertFalse($accepte('api.hironda.com.evil.example'));
        $this->assertFalse($accepte('universaltours-apixduckdns.org'));
    }
}
