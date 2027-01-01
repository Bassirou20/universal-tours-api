<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Tenant;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Sécurité de l'auto-inscription d'agence (SignupController).
 *
 * Couvre les durcissements :
 *   - le token de vérification d'email NE fuit PAS dans la réponse JSON
 *   - le honeypot anti-bot rejette une soumission « website » remplie
 *   - la politique de mot de passe (Password::defaults) refuse les mots de
 *     passe trop faibles (sans lettre+chiffre)
 *
 * Convention : DB live + DatabaseTransactions (rollback auto). Mail::fake pour
 * ne rien envoyer. Throttle désactivé (sinon le throttle:5,1 du signup
 * fausserait l'enchaînement des cas dans le même process de test).
 *
 * Lance avec : php artisan test --filter=SignupSecurityTest
 */
class SignupSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Mail::fake();
        // Le signup est rate-limité (5/min/IP) : on enlève le throttle pour
        // pouvoir enchaîner plusieurs tentatives dans la suite.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    /** Données de signup valides, email unique à chaque appel. */
    private function validPayload(array $overrides = []): array
    {
        $email = 'owner-' . Str::lower(Str::random(10)) . '@test.local';

        return array_merge([
            'agency_name'                 => 'Sécurité Voyages ' . Str::random(4),
            'phone'                       => '+221 77 000 00 00',
            'address'                     => 'Dakar',
            'owner_email'                 => $email,
            'owner_prenom'                => 'Awa',
            'owner_nom'                   => 'Test',
            'owner_password'              => 'MotDePasse1',
            'owner_password_confirmation' => 'MotDePasse1',
            'terms_accepted'              => true,
        ], $overrides);
    }

    /** @return array<string, array{string, string}> nom de l'agence, début attendu de ses références */
    public static function nomsAgence(): array
    {
        return [
            'accent au début'   => ['Élite Voyages', 'EV'],
            'chiffres au début' => ['221 Travel', 'TR'],
            'signe au milieu'   => ['Diop & Fils', 'DF'],
            'signe au début'    => ['« Téranga » Tours', 'TT'],
            'tiret isolé'       => ['Sahel - Voyages Dakar', 'SV'],
            'apostrophe'        => ["L'Évasion", 'LE'],
            'chiffres seulement' => ['1001', 'AG'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('nomsAgence')]
    public function an_agency_can_sign_up_whatever_its_name_starts_with(string $nom, string $debut): void
    {
        $payload = $this->validPayload(['agency_name' => $nom]);

        $this->postJson('/api/signup', $payload)->assertStatus(201);

        $prefixe = User::withoutGlobalScopes()->where('email', $payload['owner_email'])->firstOrFail()->agency->ref_prefix;
        $this->assertMatchesRegularExpression('/^[A-Z][A-Z0-9]{2}$/', $prefixe);
        $this->assertStringStartsWith($debut, $prefixe);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function signup_ne_fuite_pas_le_token_de_verification_email(): void
    {
        $payload = $this->validPayload();

        $res = $this->postJson('/api/signup', $payload)->assertStatus(201);

        // Le bloc user renvoyé ne doit JAMAIS contenir le token secret.
        $user = $res->json('user');
        $this->assertIsArray($user);
        $this->assertArrayNotHasKey('email_verification_token', $user);

        // Mais le token a bien été persisté en base (la vérification fonctionne).
        $created = User::where('email', $payload['owner_email'])->first();
        $this->assertNotNull($created);
        $this->assertNotNull($created->email_verification_token,
            'Le token doit exister en base — il est seulement masqué à la sérialisation');
        $this->assertNull($created->email_verified_at,
            "Un nouveau compte ne doit PAS être pré-vérifié");
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function honeypot_rejette_un_bot_qui_remplit_le_champ_website(): void
    {
        $payload = $this->validPayload(['website' => 'http://spam.example']);

        $this->postJson('/api/signup', $payload)
            ->assertStatus(422)
            ->assertJson(['message' => 'Requête invalide.']);

        // Aucune agence/aucun user ne doit avoir été créé.
        $this->assertNull(User::where('email', $payload['owner_email'])->first());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function mot_de_passe_sans_chiffre_est_refuse(): void
    {
        $payload = $this->validPayload([
            'owner_password'              => 'seulementlettres',
            'owner_password_confirmation' => 'seulementlettres',
        ]);

        $this->postJson('/api/signup', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('owner_password');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function mot_de_passe_trop_court_est_refuse(): void
    {
        $payload = $this->validPayload([
            'owner_password'              => 'Ab1',
            'owner_password_confirmation' => 'Ab1',
        ]);

        $this->postJson('/api/signup', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('owner_password');
    }
}
