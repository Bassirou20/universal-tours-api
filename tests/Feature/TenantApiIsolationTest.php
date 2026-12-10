<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\Reservation;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Isolation multi-tenant au niveau HTTP (et pas seulement au niveau modèle).
 *
 * Contrairement à MultiTenancyIsolationTest (qui teste le Global Scope Eloquent),
 * ce test prouve qu'un utilisateur connecté ne peut PAS, via l'API réelle :
 *   - lire une ressource d'une autre agence (404, pas 200 → pas de fuite)
 *   - modifier / supprimer une ressource d'une autre agence (404)
 *   - voir les données d'une autre agence dans les listes
 *
 * Les modèles « argent » (réservations, factures) sont couverts via les agences
 * seedées 1 & 2 (qui contiennent ces données), les clients via des données
 * jetables entièrement auto-portées.
 *
 * Convention : DB live (pas de RefreshDatabase). Données jetables nettoyées
 * dans tearDown.
 *
 * Lance avec : php artisan test --filter=TenantApiIsolationTest
 */
class TenantApiIsolationTest extends TestCase
{
    private Agency $agencyA;
    private Agency $agencyB;
    private User $ownerA;
    private Client $clientA;
    private Client $clientB;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();

        $this->agencyA = $this->makeActiveAgency('A');
        $this->agencyB = $this->makeActiveAgency('B');
        $this->ownerA  = $this->makeOwner($this->agencyA->id);

        $this->clientA = $this->makeClient($this->agencyA->id, 'clientA');
        $this->clientB = $this->makeClient($this->agencyB->id, 'clientB');

        Tenant::reset();
    }

    protected function tearDown(): void
    {
        // DatabaseTransactions (base TestCase) annule les écritures du test ; on remet juste le tenant à zéro.
        Tenant::reset();
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** Authentifie via le guard sanctum (sans Mockery). */
    private function auth(User $user): void
    {
        $this->actingAs($user, 'sanctum');
    }

    private function makeActiveAgency(string $tag): Agency
    {
        $suffix = strtoupper(Str::random(3));
        $agency = Agency::create([
            'name'            => "IsoTest {$tag} " . $suffix,
            'slug'            => 'iso-test-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $this->uniqueRefPrefix(),
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);

        return $agency;
    }

    /** Génère un ref_prefix (3 car. max, unique) sans collision avec l'existant. */
    private function uniqueRefPrefix(): string
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        return $prefix;
    }

    private function makeOwner(int $agencyId): User
    {
        $user = User::create([
            'agency_id' => $agencyId,
            'nom'       => 'Owner',
            'prenom'    => 'Iso',
            'email'     => 'owner-' . Str::lower(Str::random(10)) . '@test.local',
            'password'  => Hash::make('password'),
            'role'      => User::ROLE_OWNER,
            'actif'     => true,
        ]);

        return $user;
    }

    private function makeClient(int $agencyId, string $tag): Client
    {
        // BelongsToAgency auto-injecte agency_id depuis le tenant courant.
        Tenant::set($agencyId, false);
        $client = Client::create([
            'nom'    => $tag,
            'prenom' => 'Iso',
            'email'  => $tag . '-' . Str::lower(Str::random(10)) . '@test.local',
        ]);
        Tenant::reset();

        $this->assertEquals($agencyId, $client->agency_id);

        return $client;
    }

    // ── Clients (auto-portés) ────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function user_can_read_own_client(): void
    {
        $this->auth($this->ownerA);
        $this->getJson("/api/clients/{$this->clientA->id}")->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function user_cannot_read_other_agency_client(): void
    {
        $this->auth($this->ownerA);
        $this->getJson("/api/clients/{$this->clientB->id}")->assertStatus(404);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function user_cannot_update_other_agency_client(): void
    {
        $this->auth($this->ownerA);
        $this->putJson("/api/clients/{$this->clientB->id}", [
            'nom' => 'Hacked', 'prenom' => 'X',
        ])->assertStatus(404);

        // La ressource cible est restée intacte.
        $fresh = Client::withoutGlobalScopes()->find($this->clientB->id);
        $this->assertSame('clientB', $fresh->nom, "Le client d'une autre agence ne doit pas être modifié");
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function user_cannot_delete_other_agency_client(): void
    {
        $this->auth($this->ownerA);
        $this->deleteJson("/api/clients/{$this->clientB->id}")->assertStatus(404);

        $stillThere = Client::withoutGlobalScopes()->whereNull('deleted_at')->find($this->clientB->id);
        $this->assertNotNull($stillThere, "Le client d'une autre agence ne doit pas être supprimé");
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function client_list_excludes_other_agency_data(): void
    {
        $this->auth($this->ownerA);
        $res = $this->getJson('/api/clients')->assertStatus(200);

        // Le client de l'agence B ne doit JAMAIS apparaître dans la liste de A.
        $res->assertDontSee($this->clientB->email);
        $res->assertSee($this->clientA->email);
    }

    // ── Modèles « argent » via agences seedées 1 & 2 ─────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function user_cannot_read_other_agency_reservation(): void
    {
        $userOf1 = User::where('agency_id', 1)->where('actif', true)->first();
        $reservationOf2 = Reservation::withoutGlobalScopes()
            ->whereNull('deleted_at')->where('agency_id', 2)->first();

        if (! $userOf1 || ! $reservationOf2) {
            $this->markTestSkipped('Données seedées (user agence 1 + réservation agence 2) requises.');
        }

        $this->auth($userOf1);
        $this->getJson("/api/reservations/{$reservationOf2->id}")->assertStatus(404);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function user_cannot_read_other_agency_facture(): void
    {
        $userOf1 = User::where('agency_id', 1)->where('actif', true)->first();
        $factureOf2 = Facture::withoutGlobalScopes()
            ->where('agency_id', 2)->first();

        if (! $userOf1 || ! $factureOf2) {
            $this->markTestSkipped('Données seedées (user agence 1 + facture agence 2) requises.');
        }

        $this->auth($userOf1);
        $this->getJson("/api/factures/{$factureOf2->id}")->assertStatus(404);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function user_cannot_download_other_agency_facture_pdf(): void
    {
        $userOf1 = User::where('agency_id', 1)->where('actif', true)->first();
        $factureOf2 = Facture::withoutGlobalScopes()
            ->where('agency_id', 2)->first();

        if (! $userOf1 || ! $factureOf2) {
            $this->markTestSkipped('Données seedées (user agence 1 + facture agence 2) requises.');
        }

        $this->auth($userOf1);
        $this->getJson("/api/factures/{$factureOf2->id}/pdf")->assertStatus(404);
    }
}
