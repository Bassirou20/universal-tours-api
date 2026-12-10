<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Verrouille le CONTRAT DE SORTIE de l'API Client (App\Http\Resources\ClientResource).
 *
 * Objectifs :
 *   - La liste (index) conserve la forme « paginator » à plat attendue par
 *     normalizePaged côté frontend : { data:[…], current_page, last_page, total }.
 *   - Les ressources uniques (show/store/update) sont renvoyées « à plat »
 *     (pas d'enveloppe "data") grâce à JsonResource::withoutWrapping().
 *   - Aucun champ interne sur-exposé (agency_id, deleted_at) ne fuit.
 *   - Les champs consommés par le front sont tous présents.
 *
 * Convention projet : DB live (pas de RefreshDatabase), nettoyage en tearDown.
 *
 * Lance avec : php artisan test --filter=ClientResourceContractTest
 */
class ClientResourceContractTest extends TestCase
{
    private User $owner;
    private int $agencyId;

    /** Champs EXACTS que ClientResource doit exposer (ni plus, ni moins). */
    private const EXPECTED_KEYS = [
        'id', 'nom', 'prenom', 'email', 'telephone', 'adresse', 'pays', 'notes',
        'date_naissance', 'passeport_numero', 'passeport_expiration',
        'createur', 'created_at', 'updated_at',
    ];

    /** Champs internes qui ne doivent JAMAIS apparaître dans la réponse. */
    private const FORBIDDEN_KEYS = ['agency_id', 'deleted_at'];

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();

        $agency = Agency::create([
            'name'            => 'CliRes ' . Str::random(4),
            'slug'            => 'cli-res-' . Str::lower(Str::random(8)),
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

    private function makeClient(): Client
    {
        Tenant::set($this->agencyId, false);
        $client = Client::create([
            'nom'       => 'Contract',
            'prenom'    => 'Cli',
            'email'     => 'cli-' . Str::lower(Str::random(10)) . '@test.local',
            'telephone' => '+221770000000',
            'adresse'   => '1 rue du Test',
            'pays'      => 'Sénégal',
            'notes'     => 'note interne',
        ]);
        Tenant::reset();

        return $client;
    }

    // ── index : forme paginator à plat préservée ─────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function index_keeps_flat_paginator_shape(): void
    {
        $this->makeClient();
        $this->auth($this->owner);

        $res = $this->getJson('/api/clients')
            ->assertStatus(200)
            // Forme paginator native (et NON {data, meta, links}).
            ->assertJsonStructure([
                'current_page',
                'last_page',
                'per_page',
                'total',
                'data' => [['id', 'nom', 'email']],
            ]);

        // meta/links (forme Resource::collection) ne doivent PAS apparaître :
        // sinon normalizePaged casserait la pagination côté front.
        $this->assertNull($res->json('meta'), 'La liste ne doit pas être enveloppée dans "meta".');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function index_items_expose_only_whitelisted_keys(): void
    {
        $this->makeClient();
        $this->auth($this->owner);

        $res   = $this->getJson('/api/clients')->assertStatus(200);
        $first = $res->json('data.0');

        $this->assertNotNull($first, 'La liste doit contenir au moins un client.');
        $this->assertEqualsCanonicalizing(self::EXPECTED_KEYS, array_keys($first));

        foreach (self::FORBIDDEN_KEYS as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $first, "Le champ interne « {$forbidden} » ne doit pas fuiter.");
        }
    }

    // ── show : ressource unique à plat ───────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function show_returns_unwrapped_resource(): void
    {
        $client = $this->makeClient();
        $this->auth($this->owner);

        $res = $this->getJson("/api/clients/{$client->id}")
            ->assertStatus(200)
            ->assertJson(['id' => $client->id, 'nom' => 'Contract']);

        $body = $res->json();
        // Pas d'enveloppe "data" pour une ressource unique (withoutWrapping).
        $this->assertArrayHasKey('id', $body, 'La ressource doit être renvoyée à plat (pas sous "data").');
        $this->assertEqualsCanonicalizing(self::EXPECTED_KEYS, array_keys($body));

        foreach (self::FORBIDDEN_KEYS as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $body, "Le champ interne « {$forbidden} » ne doit pas fuiter.");
        }
    }

    // ── store : 201 + ressource à plat ───────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function store_returns_unwrapped_resource_with_201(): void
    {
        $this->auth($this->owner);

        $email = 'created-' . Str::lower(Str::random(10)) . '@test.local';
        $res   = $this->postJson('/api/clients', ['nom' => 'Nouveau', 'email' => $email])
            ->assertStatus(201)
            ->assertJson(['nom' => 'Nouveau', 'email' => $email]);

        $body = $res->json();
        $this->assertArrayHasKey('id', $body);
        $this->assertEqualsCanonicalizing(self::EXPECTED_KEYS, array_keys($body));
    }

    // ── update : ressource à plat reflétant la modification ──────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function update_returns_unwrapped_resource(): void
    {
        $client = $this->makeClient();
        $this->auth($this->owner);

        $res = $this->patchJson("/api/clients/{$client->id}", ['nom' => 'Modifié'])
            ->assertStatus(200)
            ->assertJson(['id' => $client->id, 'nom' => 'Modifié']);

        $this->assertEqualsCanonicalizing(self::EXPECTED_KEYS, array_keys($res->json()));
    }
}
