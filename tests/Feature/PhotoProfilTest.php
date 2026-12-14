<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Photo de profil de la personne connectée : envoi, remplacement, retrait,
 * formats refusés, et adresse exposée au front sans le chemin interne.
 */
class PhotoProfilTest extends TestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Storage::fake('public');
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $agency = Agency::create([
            'name' => 'Photo ' . Str::random(4), 'slug' => 'photo-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $this->user = User::create([
            'agency_id' => $agency->id, 'nom' => 'Ndiaye', 'prenom' => 'Awa', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'photo-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    public function test_envoi_puis_remplacement_de_la_photo(): void
    {
        $this->actingAs($this->user, 'sanctum');

        $r = $this->post('/api/me/photo', ['photo' => UploadedFile::fake()->image('moi.jpg', 512, 512)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('message', 'Photo de profil enregistrée.');
        $premiere = $this->user->fresh()->photo_path;
        $this->assertNotNull($premiere);
        Storage::disk('public')->assertExists($premiere);
        $this->assertStringContainsString('user-photos/user-' . $this->user->id . '-', $premiere);
        $this->assertNotNull($r->json('user.photo_url'));
        $this->assertArrayNotHasKey('photo_path', $r->json('user'));

        // Une nouvelle photo remplace l'ancienne et supprime son fichier
        $this->post('/api/me/photo', ['photo' => UploadedFile::fake()->image('autre.png', 400, 400)], ['Accept' => 'application/json'])->assertOk();
        $seconde = $this->user->fresh()->photo_path;
        $this->assertNotSame($premiere, $seconde);
        Storage::disk('public')->assertMissing($premiere);
        Storage::disk('public')->assertExists($seconde);

        // /me expose l'adresse, jamais le chemin interne
        $me = $this->getJson('/api/me')->assertOk();
        $this->assertSame(Storage::disk('public')->url($seconde), $me->json('photo_url'));
        $this->assertArrayNotHasKey('photo_path', $me->json());
    }

    public function test_retrait_de_la_photo(): void
    {
        $this->actingAs($this->user, 'sanctum');
        $this->post('/api/me/photo', ['photo' => UploadedFile::fake()->image('moi.jpg', 300, 300)], ['Accept' => 'application/json'])->assertOk();
        $chemin = $this->user->fresh()->photo_path;

        $this->deleteJson('/api/me/photo')->assertOk()->assertJsonPath('user.photo_url', null);
        $this->assertNull($this->user->fresh()->photo_path);
        Storage::disk('public')->assertMissing($chemin);

        // Sans photo : rien à faire, pas d'erreur
        $this->deleteJson('/api/me/photo')->assertOk();
    }

    public function test_formats_et_taille_refuses(): void
    {
        $this->actingAs($this->user, 'sanctum');

        $this->post('/api/me/photo', ['photo' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('photo');
        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->post('/api/me/photo', ['photo' => $svg], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->post('/api/me/photo', ['photo' => UploadedFile::fake()->image('enorme.jpg')->size(6000)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->post('/api/me/photo', [], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('photo');

        $this->assertNull($this->user->fresh()->photo_path);
    }

    public function test_email_non_confirme_peut_quand_meme_changer_sa_photo(): void
    {
        $this->user->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($this->user, 'sanctum');

        $this->post('/api/me/photo', ['photo' => UploadedFile::fake()->image('moi.jpg', 200, 200)], ['Accept' => 'application/json'])->assertOk();
    }

    public function test_la_liste_de_l_equipe_montre_la_photo(): void
    {
        $this->actingAs($this->user, 'sanctum');
        $this->post('/api/me/photo', ['photo' => UploadedFile::fake()->image('moi.jpg', 200, 200)], ['Accept' => 'application/json'])->assertOk();

        $ligne = collect($this->getJson('/api/users')->assertOk()->json('data'))->firstWhere('id', $this->user->id);
        $this->assertSame(Storage::disk('public')->url($this->user->fresh()->photo_path), $ligne['photo_url']);
        $this->assertArrayNotHasKey('photo_path', $ligne);
    }

    public function test_la_photo_revient_a_la_reconnexion(): void
    {
        $this->actingAs($this->user, 'sanctum');
        $this->post('/api/me/photo', ['photo' => UploadedFile::fake()->image('moi.jpg', 200, 200)], ['Accept' => 'application/json'])->assertOk();
        $url = Storage::disk('public')->url($this->user->fresh()->photo_path);

        // La réponse de connexion porte déjà la photo : le front n'a pas à recharger la page
        $this->app['auth']->forgetGuards();
        $r = $this->postJson('/api/login', ['email' => $this->user->email, 'password' => 'password'])->assertOk();
        $this->assertSame($url, $r->json('user.photo_url'));
        $this->assertArrayNotHasKey('photo_path', $r->json('user'));
    }

    public function test_photo_reservee_aux_personnes_connectees(): void
    {
        $this->post('/api/me/photo', ['photo' => UploadedFile::fake()->image('moi.jpg')], ['Accept' => 'application/json'])->assertStatus(401);
        $this->deleteJson('/api/me/photo')->assertStatus(401);
    }
}
