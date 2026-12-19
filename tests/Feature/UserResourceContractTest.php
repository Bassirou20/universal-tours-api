<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Fournisseur;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Verrouille les contrats de sortie des ressources « simples » :
 *   - UserResource       : AUCUN secret ne doit fuiter (password, remember_token,
 *                          email_verification_token) — gain sécurité principal.
 *   - FournisseurResource: modèle guarded=['id'] → on vérifie que les colonnes
 *                          internes (agency_id) ne sont plus sérialisées.
 *
 * Convention projet : DB live (pas de RefreshDatabase), nettoyage en tearDown.
 *
 * Lance avec : php artisan test --filter=UserResourceContractTest
 */
class UserResourceContractTest extends TestCase
{
    private User $owner;
    private int $agencyId;

    /** Champs attendus dans UserResource (ni plus, ni moins). */
    private const USER_KEYS = [
        'id', 'agency_id', 'prenom', 'nom', 'email', 'telephone', 'role', 'actif',
        'must_change_password', 'email_verified_at', 'last_login_at',
        'created_at', 'updated_at',
        // Adresse publique de la photo de profil (le chemin interne photo_path reste caché)
        'photo_url',
        // Protégé par un code après le mot de passe (oui ou non, jamais le secret)
        'double_verification',
    ];

    /** Champs sensibles qui ne doivent JAMAIS apparaître. */
    private const USER_FORBIDDEN = ['password', 'remember_token', 'email_verification_token', 'photo_path',
        'double_secret', 'double_codes', 'double_dernier_pas', 'appareils'];

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();

        $agency = Agency::create([
            'name'            => 'UsrRes ' . Str::random(4),
            'slug'            => 'usr-res-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $this->uniqueRefPrefix(),
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);
        $this->agencyId           = $agency->id;

        $this->owner = User::create([
            'agency_id' => $agency->id,
            'nom'       => 'Owner',
            'prenom'    => 'Res',
            'email'     => 'owner-' . Str::lower(Str::random(10)) . '@test.local',
            'password'  => Hash::make('password'),
            'role'      => User::ROLE_OWNER,
            'actif'     => true,
        ]);
    }

    protected function tearDown(): void
    {
        // DatabaseTransactions (base TestCase) annule les écritures du test ; on remet juste le tenant à zéro.
        Tenant::reset();
        parent::tearDown();
    }

    private function uniqueRefPrefix(): string
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        return $prefix;
    }

    private function auth(User $user): void
    {
        $this->actingAs($user, 'sanctum');
    }

    private function makeTeamUser(): User
    {
        $user = User::create([
            'agency_id'                => $this->agencyId,
            'nom'                      => 'Member',
            'prenom'                   => 'Team',
            'email'                    => 'member-' . Str::lower(Str::random(10)) . '@test.local',
            'password'                 => Hash::make('secret-password'),
            'role'                     => User::ROLE_AGENT,
            'actif'                    => true,
            // Champ fillable qui fuitait dans les réponses brutes avant la Resource.
            'email_verification_token' => Str::random(40),
        ]);

        return $user;
    }

    // ── SÉCURITÉ : aucun secret ne fuite ─────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function user_show_never_leaks_secrets(): void
    {
        $target = $this->makeTeamUser();
        $this->auth($this->owner);

        $body = $this->getJson("/api/users/{$target->id}")
            ->assertStatus(200)
            ->json();

        $this->assertEqualsCanonicalizing(self::USER_KEYS, array_keys($body));

        foreach (self::USER_FORBIDDEN as $secret) {
            $this->assertArrayNotHasKey($secret, $body, "Le secret « {$secret} » ne doit JAMAIS être exposé.");
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function user_index_items_never_leak_secrets(): void
    {
        $this->makeTeamUser();
        $this->auth($this->owner);

        $items = $this->getJson('/api/users')
            ->assertStatus(200)
            ->json('data');

        $this->assertNotEmpty($items, 'La liste des utilisateurs ne doit pas être vide.');

        foreach ($items as $row) {
            foreach (self::USER_FORBIDDEN as $secret) {
                $this->assertArrayNotHasKey($secret, $row, "Le secret « {$secret} » ne doit pas fuiter dans la liste.");
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function user_index_keeps_flat_paginator_shape(): void
    {
        $this->auth($this->owner);

        $res = $this->getJson('/api/users')
            ->assertStatus(200)
            ->assertJsonStructure(['current_page', 'last_page', 'per_page', 'total', 'data']);

        $this->assertNull($res->json('meta'), 'La liste ne doit pas être enveloppée dans "meta".');
    }

    // ── Fournisseur : plus de sur-exposition de colonnes internes ────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function fournisseur_show_hides_internal_columns(): void
    {
        Tenant::set($this->agencyId, false);
        $f = Fournisseur::create([
            'nom'       => 'ACME ' . Str::random(4),
            'email'     => 'acme-' . Str::lower(Str::random(10)) . '@test.local',
            'telephone' => '+221770000000',
            'site_web'  => 'https://acme.test',
        ]);
        Tenant::reset();

        $this->auth($this->owner);

        $body = $this->getJson("/api/fournisseurs/{$f->id}")
            ->assertStatus(200)
            ->assertJson(['id' => $f->id, 'nom' => $f->nom])
            ->json();

        $this->assertArrayNotHasKey('agency_id', $body, 'agency_id (interne) ne doit pas être exposé.');
        $this->assertEqualsCanonicalizing(
            ['id', 'nom', 'type', 'email', 'telephone', 'site_web', 'description', 'createur', 'created_at', 'updated_at'],
            array_keys($body),
        );
    }
}
