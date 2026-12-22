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
 * Sécurité multi-tenancy au niveau HTTP — anti-spoofing du header X-Agency-Id.
 *
 * Les tests d'isolation Eloquent (MultiTenancyIsolationTest) prouvent que le
 * Global Scope filtre par agence. Ce test complète la chaîne côté HTTP :
 *
 *   1. Un utilisateur NORMAL (owner/admin/agent) ne peut PAS changer de tenant
 *      en forgeant l'en-tête `X-Agency-Id` : le middleware SetTenantContext
 *      ignore l'en-tête pour les non-super_admin et force l'agence du compte.
 *   2. Le route-model binding (`/clients/{client}`) ne fuit pas une ressource
 *      d'une autre agence (404), même avec un en-tête forgé.
 *   3. Contrôle positif : un super_admin PEUT cibler une agence via X-Agency-Id,
 *      une fois que le propriétaire lui a ouvert l'accès (AccesSupport) ; sans
 *      cet accord, il est refusé.
 *
 * Convention : DB live + DatabaseTransactions (base TestCase). Tenant remis à
 * zéro autour de chaque test.
 *
 * Lance avec : php artisan test --filter=TenantSpoofingTest
 */
class TenantSpoofingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function uniqueRefPrefix(): string
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        return $prefix;
    }

    /** Agence active (abonnement payé) — pas de restriction d'abonnement. */
    private function makeAgency(): Agency
    {
        return Agency::create([
            'name'            => 'Tenant ' . Str::random(4),
            'slug'            => 'tenant-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $this->uniqueRefPrefix(),
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);
    }

    private function makeOwner(int $agencyId): User
    {
        return User::create([
            'agency_id'         => $agencyId,
            'nom'               => 'Owner',
            'prenom'            => 'Tenant',
            'email'             => 'owner-' . Str::lower(Str::random(10)) . '@test.local',
            'password'          => Hash::make('password'),
            'role'              => User::ROLE_OWNER,
            'actif'             => true,
            'email_verified_at' => now(),
        ]);
    }

    private function makeSuperAdmin(): User
    {
        return User::create([
            'agency_id'         => null,
            'nom'               => 'Super',
            'prenom'            => 'Admin',
            'email'             => 'super-' . Str::lower(Str::random(10)) . '@test.local',
            'password'          => Hash::make('password'),
            'role'              => User::ROLE_SUPER_ADMIN,
            'actif'             => true,
            'email_verified_at' => now(),
        ]);
    }

    /** Crée un client rattaché à l'agence donnée (avec un nom unique repérable). */
    private function makeClient(int $agencyId, string $nom): Client
    {
        Tenant::set($agencyId, false);
        $client = Client::create([
            'nom'    => $nom,
            'prenom' => 'Cli',
            'email'  => 'cli-' . Str::lower(Str::random(10)) . '@test.local',
        ]);
        Tenant::reset();

        return $client;
    }

    // ── 1. Anti-spoofing sur une liste ───────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function normal_user_cannot_spoof_x_agency_id_to_list_another_agency(): void
    {
        $agencyA = $this->makeAgency();
        $agencyB = $this->makeAgency();

        $ownerA = $this->makeOwner($agencyA->id);
        $this->makeClient($agencyA->id, 'OwnClientA');
        $this->makeClient($agencyB->id, 'SecretClientB');

        $this->actingAs($ownerA, 'sanctum');

        // L'owner A force X-Agency-Id vers l'agence B. Le middleware doit IGNORER
        // l'en-tête et rester scopé sur l'agence A.
        $res = $this->withHeader('X-Agency-Id', (string) $agencyB->id)
            ->getJson('/api/clients')
            ->assertStatus(200);

        $res->assertJsonFragment(['nom' => 'OwnClientA']);
        $res->assertJsonMissing(['nom' => 'SecretClientB']);
    }

    // ── 2. Anti-IDOR sur le route-model binding ──────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function normal_user_cannot_read_other_agency_record_even_with_forged_header(): void
    {
        $agencyA = $this->makeAgency();
        $agencyB = $this->makeAgency();

        $ownerA  = $this->makeOwner($agencyA->id);
        $clientB = $this->makeClient($agencyB->id, 'SecretClientB');

        $this->actingAs($ownerA, 'sanctum');

        // Sans en-tête : le Global Scope d'agence empêche de résoudre le client B → 404.
        $this->getJson("/api/clients/{$clientB->id}")->assertStatus(404);

        // Avec en-tête forgé : toujours 404 (l'en-tête est ignoré pour un non-super_admin).
        $this->withHeader('X-Agency-Id', (string) $agencyB->id)
            ->getJson("/api/clients/{$clientB->id}")
            ->assertStatus(404);
    }

    // ── 3. Contrôle positif : super_admin peut cibler via X-Agency-Id ────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function super_admin_can_target_an_agency_via_x_agency_id(): void
    {
        $agencyB = $this->makeAgency();
        $this->makeClient($agencyB->id, 'SecretClientB');

        $superAdmin = $this->makeSuperAdmin();
        $this->actingAs($superAdmin, 'sanctum');

        // Sans l'accord du propriétaire : refusé, avec un code que l'appli reconnaît
        $this->withHeader('X-Agency-Id', (string) $agencyB->id)
            ->getJson('/api/clients')
            ->assertStatus(403)
            ->assertJsonPath('code', 'acces_support_requis')
            ->assertJsonMissing(['nom' => 'SecretClientB']);

        // Accès accordé : il voit les clients de l'agence B
        \App\Models\AccesSupport::create(['agency_id' => $agencyB->id, 'demande_par' => $superAdmin->id, 'motif' => 'Contrôle',
            'duree_heures' => 1, 'statut' => \App\Models\AccesSupport::ACCORDEE, 'expire_le' => now()->addHour()]);
        $this->withHeader('X-Agency-Id', (string) $agencyB->id)
            ->getJson('/api/clients')
            ->assertStatus(200)
            ->assertJsonFragment(['nom' => 'SecretClientB']);
    }
}
