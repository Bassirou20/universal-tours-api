<?php

namespace Tests\Feature;

use App\Mail\PlatformAnnouncementMail;
use App\Models\Agency;
use App\Models\Notification;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Tests d'autorisation + validation de la diffusion d'annonces plateforme
 * (POST /api/super-admin/announcements).
 *
 * Vérifie que :
 *   - seul un super_admin peut diffuser (owner/agent → 403, anonyme → 401)
 *   - la validation rejette les payloads invalides (422)
 *   - une diffusion crée des notifications in-app par agence, JAMAIS de
 *     notification avec agency_id NULL (pas de fuite vers le super_admin)
 *   - l'option send_email déclenche bien le mailable brandé
 *
 * Convention : DB live (pas de RefreshDatabase). Mail::fake() pour ne rien
 * envoyer. Les notifications créées sont nettoyées via un watermark.
 *
 * Lance avec : php artisan test --filter=AnnouncementAuthorizationTest
 */
class AnnouncementAuthorizationTest extends TestCase
{
    private int $notifWatermark = 0;

    private Agency $agency;
    private User $owner;
    private User $agent;
    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Mail::fake();

        $this->agency     = $this->makeActiveAgency();
        $this->owner      = $this->makeUser($this->agency->id, User::ROLE_OWNER);
        $this->agent      = $this->makeUser($this->agency->id, User::ROLE_AGENT);
        $this->superAdmin = $this->makeUser(null, User::ROLE_SUPER_ADMIN);

        $this->notifWatermark = (int) (Notification::withoutGlobalScopes()->max('id') ?? 0);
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

    private function makeActiveAgency(): Agency
    {
        $suffix = strtoupper(Str::random(3));
        $agency = Agency::create([
            'name'            => 'AnnounceTest ' . $suffix,
            'slug'            => 'announce-test-' . Str::lower(Str::random(8)),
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

    private function makeUser(?int $agencyId, string $role): User
    {
        $user = User::create([
            'agency_id' => $agencyId,
            'nom'       => 'Test',
            'prenom'    => ucfirst($role),
            'email'     => $role . '-' . Str::lower(Str::random(10)) . '@test.local',
            'password'  => Hash::make('password'),
            'role'      => $role,
            'actif'     => true,
        ]);

        return $user;
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'title'      => 'Maintenance planifiée',
            'body'       => 'Le service sera **indisponible** samedi de 2h à 4h.',
            'audience'   => 'admins',
            'send_email' => false,
        ], $overrides);
    }

    // ── Autorisation ─────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function agent_cannot_announce(): void
    {
        $this->auth($this->agent);
        $this->postJson('/api/super-admin/announcements', $this->validPayload())
            ->assertStatus(403);
        Mail::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function owner_cannot_announce(): void
    {
        $this->auth($this->owner);
        $this->postJson('/api/super-admin/announcements', $this->validPayload())
            ->assertStatus(403);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function unauthenticated_cannot_announce(): void
    {
        $this->postJson('/api/super-admin/announcements', $this->validPayload())
            ->assertStatus(401);
    }

    // ── Diffusion réelle ─────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function super_admin_can_announce_and_notifies_agencies(): void
    {
        $this->auth($this->superAdmin);

        $res = $this->postJson('/api/super-admin/announcements', $this->validPayload())
            ->assertStatus(200)
            ->assertJsonStructure(['message', 'notified', 'emails_a_envoyer']);

        $this->assertGreaterThan(0, $res->json('notified'), 'La diffusion doit créer des notifications');
        $this->assertSame(0, $res->json('emails_a_envoyer'), "send_email=false ne doit envoyer aucun email");
        Mail::assertNothingSent();

        // SÉCURITÉ : aucune notification d'annonce ne doit avoir agency_id NULL
        // (sinon elle fuiterait vers le super_admin / hors périmètre agence).
        $orphans = Notification::withoutGlobalScopes()
            ->where('id', '>', $this->notifWatermark)
            ->where('type', 'platform_announcement')
            ->whereNull('agency_id')
            ->count();
        $this->assertSame(0, $orphans, 'Une annonce ne doit jamais créer de notification sans agence');

        $created = Notification::withoutGlobalScopes()
            ->where('id', '>', $this->notifWatermark)
            ->where('type', 'platform_announcement')
            ->count();
        $this->assertGreaterThan(0, $created);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function super_admin_announce_with_email_sends_branded_mail(): void
    {
        $this->auth($this->superAdmin);

        $res = $this->postJson('/api/super-admin/announcements', $this->validPayload([
            'send_email' => true,
        ]))->assertStatus(200);

        // La réponse n'attend pas les e-mails : ils partent juste après, puis le bilan arrive
        $prevus = $res->json('emails_a_envoyer');
        $this->assertGreaterThan(0, $prevus);
        $this->assertStringContainsString("en cours d'envoi", $res->json('message'));
        Mail::assertSent(PlatformAnnouncementMail::class, $prevus);
        $bilan = Notification::withoutGlobalScopes()
            ->where('id', '>', $this->notifWatermark)
            ->where('type', 'annonce_envoyee')
            ->where('user_id', $this->superAdmin->id)
            ->first();
        $this->assertNotNull($bilan, 'Le super-admin reçoit le bilan des e-mails');
        $this->assertStringContainsString("{$prevus} e-mail", $bilan->title);
        $this->assertStringNotContainsString('échec', $bilan->title);
    }

    // ── Validation ───────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function announce_requires_title_and_body(): void
    {
        $this->auth($this->superAdmin);

        $this->postJson('/api/super-admin/announcements', ['body' => 'sans titre'])
            ->assertStatus(422)->assertJsonValidationErrors(['title']);

        $this->postJson('/api/super-admin/announcements', ['title' => 'sans corps'])
            ->assertStatus(422)->assertJsonValidationErrors(['body']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function announce_rejects_invalid_audience(): void
    {
        $this->auth($this->superAdmin);

        $this->postJson('/api/super-admin/announcements', $this->validPayload([
            'audience' => 'everyone',
        ]))->assertStatus(422)->assertJsonValidationErrors(['audience']);
    }
}
