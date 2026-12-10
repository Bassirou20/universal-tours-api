<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Tests du contrat d'erreur unifié de l'API (App\Exceptions\Handler).
 *
 * Toute erreur API doit renvoyer un JSON normalisé { message, code, errors? }
 * avec le bon statut HTTP — jamais de page HTML ni de stacktrace.
 *
 * Lance avec : php artisan test --filter=ApiErrorFormatTest
 */
class ApiErrorFormatTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();

        $agency = Agency::create([
            'name'            => 'ErrFmt ' . Str::random(4),
            'slug'            => 'err-fmt-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $this->uniqueRefPrefix(),
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);

        $this->owner = User::create([
            'agency_id' => $agency->id,
            'nom'       => 'Owner',
            'prenom'    => 'Err',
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

    #[\PHPUnit\Framework\Attributes\Test]
    public function unauthenticated_returns_normalized_401(): void
    {
        $this->getJson('/api/clients')
            ->assertStatus(401)
            ->assertJson(['code' => 'unauthenticated'])
            ->assertJsonStructure(['message', 'code']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function not_found_returns_normalized_404(): void
    {
        $this->auth($this->owner);

        $this->getJson('/api/clients/999999999')
            ->assertStatus(404)
            ->assertJson(['code' => 'not_found'])
            ->assertJsonStructure(['message', 'code']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function validation_error_returns_normalized_422(): void
    {
        $this->auth($this->owner);

        $res = $this->postJson('/api/clients', []) // nom manquant
            ->assertStatus(422)
            ->assertJson(['code' => 'validation_error'])
            ->assertJsonStructure(['message', 'code', 'errors' => ['nom']]);

        // Le message de tête doit rester parlant (1er message d'erreur), non vide.
        $this->assertNotEmpty($res->json('message'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function method_not_allowed_returns_normalized_405(): void
    {
        $this->auth($this->owner);

        // /api/dashboard n'existe qu'en GET → DELETE déclenche un 405.
        $this->deleteJson('/api/dashboard')
            ->assertStatus(405)
            ->assertJson(['code' => 'method_not_allowed'])
            ->assertJsonStructure(['message', 'code']);
    }
}
