<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Création du super-admin en ligne de commande : mot de passe tapé au clavier,
 * jamais un compte d'agence transformé.
 */
class CreerSuperAdminTest extends TestCase
{
    private const MDP = 'Mot de passe (8 caractères minimum, rien ne s\'affiche)';
    private const MDP_BIS = 'Le même mot de passe, encore une fois';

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

    private function email(): string
    {
        return 'sa-cmd-' . Str::lower(Str::random(10)) . '@test.local';
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_creates_a_platform_super_admin_with_a_typed_password(): void
    {
        $email = $this->email();

        $this->artisan('plateforme:super-admin', ['email' => strtoupper($email)])
            ->expectsQuestion('Prénom', 'Awa')
            ->expectsQuestion('Nom', 'Ndiaye')
            ->expectsQuestion(self::MDP, 'court')
            ->expectsOutputToContain('Trop court')
            ->expectsQuestion(self::MDP, 'motdepasse-solide')
            ->expectsQuestion(self::MDP_BIS, 'autre-chose')
            ->expectsOutputToContain('différents')
            ->expectsQuestion(self::MDP, 'motdepasse-solide')
            ->expectsQuestion(self::MDP_BIS, 'motdepasse-solide')
            ->expectsOutputToContain('Compte super-admin créé')
            ->assertSuccessful();

        $u = User::where('email', $email)->firstOrFail();
        $this->assertSame(User::ROLE_SUPER_ADMIN, $u->role);
        $this->assertNull($u->agency_id);
        $this->assertSame('Awa', $u->prenom);
        $this->assertSame('Ndiaye', $u->nom);
        $this->assertTrue((bool) $u->actif);
        $this->assertNotNull($u->email_verified_at);
        $this->assertFalse((bool) $u->must_change_password);
        $this->assertTrue(Hash::check('motdepasse-solide', $u->password));

        // Le compte se connecte et voit les pages de la plateforme
        $token = $this->postJson('/api/login', ['email' => $email, 'password' => 'motdepasse-solide'])
            ->assertOk()->json('token');
        $this->assertNotEmpty($token);
        $this->withToken($token)->getJson('/api/super-admin/agencies')->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_never_turns_an_agency_account_into_a_super_admin(): void
    {
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $agence = Agency::create([
            'name' => 'Agence SA cmd', 'slug' => 'agence-sa-cmd-' . Str::lower(Str::random(6)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE,
        ]);
        $owner = User::create([
            'agency_id' => $agence->id, 'nom' => 'Owner', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => $this->email(), 'password' => Hash::make('password'),
        ]);

        $this->artisan('plateforme:super-admin', ['email' => $owner->email])
            ->expectsOutputToContain('existe déjà dans une agence')
            ->assertFailed();

        $owner->refresh();
        $this->assertSame(User::ROLE_OWNER, $owner->role);
        $this->assertSame($agence->id, $owner->agency_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function an_existing_super_admin_is_left_alone_unless_a_new_password_is_asked(): void
    {
        $sa = User::create([
            'agency_id' => null, 'nom' => 'SA', 'role' => User::ROLE_SUPER_ADMIN, 'actif' => true,
            'email' => $this->email(), 'password' => Hash::make('ancien-mdp-123'),
        ]);

        $this->artisan('plateforme:super-admin', ['email' => $sa->email])
            ->expectsOutputToContain('déjà super-admin')
            ->assertSuccessful();
        $this->assertTrue(Hash::check('ancien-mdp-123', $sa->fresh()->password));

        $this->artisan('plateforme:super-admin', ['email' => $sa->email, '--mot-de-passe' => true])
            ->expectsQuestion(self::MDP, 'nouveau-mdp-456')
            ->expectsQuestion(self::MDP_BIS, 'nouveau-mdp-456')
            ->assertSuccessful();
        $this->assertTrue(Hash::check('nouveau-mdp-456', $sa->fresh()->password));
        $this->assertSame(1, User::where('email', $sa->email)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function three_failed_attempts_create_nothing(): void
    {
        $email = $this->email();

        $this->artisan('plateforme:super-admin', ['email' => $email])
            ->expectsQuestion('Prénom', '')
            ->expectsQuestion('Nom', 'Diop')
            ->expectsQuestion(self::MDP, 'court')
            ->expectsQuestion(self::MDP, 'abc')
            ->expectsQuestion(self::MDP, 'xyz')
            ->expectsOutputToContain('aucun compte')
            ->assertFailed();

        $this->assertFalse(User::where('email', $email)->exists());
    }
}
