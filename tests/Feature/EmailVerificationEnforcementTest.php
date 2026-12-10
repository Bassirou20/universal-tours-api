<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Application de la vérification d'email (EnsureEmailVerified).
 *
 * La vérification est désactivée par défaut en environnement de test (voir
 * phpunit.xml). Ce test l'active EXPLICITEMENT pour valider que :
 *   - un utilisateur dont l'email n'est PAS vérifié peut LIRE (GET) mais pas
 *     muter (403 `email_not_verified`)
 *   - un utilisateur vérifié n'a aucune restriction
 *   - un super_admin n'est jamais bloqué (ici implicite : agences/owner)
 *
 * Lance avec : php artisan test --filter=EmailVerificationEnforcementTest
 */
class EmailVerificationEnforcementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        // On ACTIVE l'enforcement pour ce test (le middleware lit la config au runtime).
        config(['auth.enforce_email_verification' => true]);
    }

    protected function tearDown(): void
    {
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

    /** Agence active (abonnement payé) — pour isoler la restriction email. */
    private function makeActiveAgency(): Agency
    {
        return Agency::create([
            'name'            => 'EmailAg ' . Str::random(4),
            'slug'            => 'email-ag-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $this->uniqueRefPrefix(),
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);
    }

    private function makeOwner(int $agencyId, bool $verified): User
    {
        return User::create([
            'agency_id'         => $agencyId,
            'nom'               => 'Owner',
            'prenom'            => 'Mail',
            'email'             => 'owner-' . Str::lower(Str::random(10)) . '@test.local',
            'password'          => Hash::make('password'),
            'role'              => User::ROLE_OWNER,
            'actif'             => true,
            'email_verified_at' => $verified ? now() : null,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function unverified_user_can_read(): void
    {
        $agency = $this->makeActiveAgency();
        $owner  = $this->makeOwner($agency->id, verified: false);

        $this->actingAs($owner, 'sanctum');
        $this->getJson('/api/clients')->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function unverified_user_cannot_mutate(): void
    {
        $agency = $this->makeActiveAgency();
        $owner  = $this->makeOwner($agency->id, verified: false);

        $this->actingAs($owner, 'sanctum');
        $this->postJson('/api/clients', [
            'nom'   => 'Bloqué',
            'email' => 'blk-' . Str::lower(Str::random(8)) . '@test.local',
        ])
            ->assertStatus(403)
            ->assertJson(['code' => 'email_not_verified']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function verified_user_can_mutate(): void
    {
        $agency = $this->makeActiveAgency();
        $owner  = $this->makeOwner($agency->id, verified: true);

        $this->actingAs($owner, 'sanctum');
        $this->postJson('/api/clients', [
            'nom'   => 'Autorisé',
            'email' => 'ok-' . Str::lower(Str::random(8)) . '@test.local',
        ])->assertStatus(201);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function unverified_user_can_resend_verification(): void
    {
        $agency = $this->makeActiveAgency();
        $owner  = $this->makeOwner($agency->id, verified: false);

        $this->actingAs($owner, 'sanctum');
        // La route de renvoi du lien est whitelistée : elle ne doit PAS être
        // bloquée par email_not_verified (sinon impossible de se débloquer).
        $res = $this->postJson('/api/email/resend-verification', []);

        $this->assertNotSame('email_not_verified', $res->json('code'),
            'Le renvoi du lien de vérification ne doit jamais être bloqué');
    }
}
