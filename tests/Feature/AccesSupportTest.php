<?php

namespace Tests\Feature;

use App\Mail\AccesSupportMail;
use App\Mail\MessageProprietaireMail;
use App\Models\AccesSupport;
use App\Models\ActivityLog;
use App\Models\Agency;
use App\Models\Notification;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Le super-admin n'entre dans une agence qu'avec l'accord de son propriétaire. */
class AccesSupportTest extends TestCase
{
    private Agency $agence;
    private User $patron;
    private User $admin;
    private User $agent;
    private User $sa;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Mail::fake();
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $this->agence = Agency::create(['name' => 'Support ' . Str::random(4), 'slug' => 'support-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $u = fn (?int $agence, string $role, string $nom) => User::create(['agency_id' => $agence, 'nom' => $nom, 'prenom' => 'Test', 'role' => $role, 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password'), 'email_verified_at' => now()]);
        $this->patron = $u($this->agence->id, User::ROLE_OWNER, 'Patron');
        $this->admin = $u($this->agence->id, User::ROLE_ADMIN, 'Admin');
        $this->agent = $u($this->agence->id, User::ROLE_AGENT, 'Agent');
        $this->sa = $u(null, User::ROLE_SUPER_ADMIN, 'Support');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function entrer()
    {
        return $this->actingAs($this->sa, 'sanctum')->withHeader('X-Agency-Id', (string) $this->agence->id)->getJson('/api/clients');
    }

    private function demander(array $o = []): int
    {
        return $this->actingAs($this->sa, 'sanctum')->withHeaders(['X-Agency-Id' => ''])
            ->postJson("/api/super-admin/agencies/{$this->agence->id}/acces", $o + ['motif' => 'Les factures ne sortent plus en PDF', 'duree_heures' => 4])
            ->assertCreated()->json('acces.id');
    }

    #[Test]
    public function the_owner_is_asked_by_email_and_can_open_then_close_the_agency(): void
    {
        $this->entrer()->assertForbidden()->assertJsonPath('code', 'acces_support_requis');

        $id = $this->demander();
        // Le propriétaire est prévenu dans l'appli et par e-mail ; l'admin et l'agent non
        Mail::assertSent(AccesSupportMail::class, fn ($m) => $m->hasTo($this->patron->email) && $m->cas === AccesSupportMail::DEMANDE);
        Mail::assertNotSent(AccesSupportMail::class, fn ($m) => $m->hasTo($this->admin->email) || $m->hasTo($this->agent->email));
        $this->assertTrue(Notification::withoutGlobalScopes()->where('user_id', $this->patron->id)->where('type', 'acces_support')->exists());
        // Toujours fermé tant qu'il n'a pas répondu ; une seconde demande est refusée
        $this->entrer()->assertForbidden();
        $this->actingAs($this->sa, 'sanctum')->postJson("/api/super-admin/agencies/{$this->agence->id}/acces", ['motif' => 'Encore', 'duree_heures' => 1])->assertStatus(409);

        // Ni l'agent, ni l'admin (il y a un propriétaire) ne peuvent répondre
        $this->actingAs($this->agent, 'sanctum')->postJson("/api/agency/acces-support/{$id}/accorder")->assertForbidden();
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/agency/acces-support/{$id}/accorder")->assertForbidden();
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/agency/acces-support')->assertOk()->assertJsonPath('peut_repondre', false);

        $this->actingAs($this->patron, 'sanctum')->getJson('/api/agency/acces-support')->assertOk()
            ->assertJsonPath('peut_repondre', true)->assertJsonPath('data.0.etat', 'en_attente')->assertJsonPath('data.0.motif', 'Les factures ne sortent plus en PDF');
        $this->actingAs($this->patron, 'sanctum')->postJson("/api/agency/acces-support/{$id}/accorder")->assertOk()->assertJsonPath('acces.etat', 'accordee');
        Mail::assertSent(AccesSupportMail::class, fn ($m) => $m->hasTo($this->sa->email) && $m->cas === AccesSupportMail::ACCORDEE);
        $this->assertEqualsWithDelta(now()->addHours(4)->timestamp, AccesSupport::find($id)->expire_le->timestamp, 5);

        $this->entrer()->assertOk();
        // Les autres agences restent fermées
        do {
            $p2 = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $p2)->exists());
        $autre = Agency::create(['name' => 'Autre', 'slug' => 'autre-' . Str::lower(Str::random(8)), 'ref_prefix' => $p2,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $this->actingAs($this->sa, 'sanctum')->withHeader('X-Agency-Id', (string) $autre->id)->getJson('/api/clients')->assertForbidden();

        // L'administrateur peut fermer l'accès avant l'heure ; tout est au journal de l'agence
        $this->actingAs($this->admin, 'sanctum')->withHeaders(['X-Agency-Id' => ''])->postJson("/api/agency/acces-support/{$id}/terminer")->assertOk()->assertJsonPath('acces.etat', 'terminee');
        $this->entrer()->assertForbidden();
        $this->assertSame(3, ActivityLog::withoutGlobalScopes()->where('agency_id', $this->agence->id)->where('action', 'acces_support')->count());
    }

    #[Test]
    public function an_access_ends_on_its_own_and_a_refusal_keeps_the_agency_closed(): void
    {
        $id = $this->demander(['duree_heures' => 1]);
        $this->actingAs($this->patron, 'sanctum')->postJson("/api/agency/acces-support/{$id}/refuser", ['reponse' => 'Pas maintenant, je vous appelle'])
            ->assertOk()->assertJsonPath('acces.etat', 'refusee');
        Mail::assertSent(AccesSupportMail::class, fn ($m) => $m->hasTo($this->sa->email) && $m->cas === AccesSupportMail::REFUSEE);
        $this->entrer()->assertForbidden();
        // On ne répond pas deux fois
        $this->actingAs($this->patron, 'sanctum')->postJson("/api/agency/acces-support/{$id}/accorder")->assertStatus(409);

        $id = $this->demander(['duree_heures' => 1]);
        $this->actingAs($this->patron, 'sanctum')->postJson("/api/agency/acces-support/{$id}/accorder")->assertOk();
        $this->entrer()->assertOk();
        $this->travel(61)->minutes();
        $this->entrer()->assertForbidden();
        $this->actingAs($this->sa, 'sanctum')->withHeaders(['X-Agency-Id' => ''])->getJson("/api/super-admin/agencies/{$this->agence->id}/acces")->assertOk()->assertJsonPath('acces', null);
    }

    #[Test]
    public function a_request_without_answer_expires_and_admins_answer_when_there_is_no_owner(): void
    {
        $id = $this->demander();
        $this->travel(49)->hours();
        $this->actingAs($this->patron, 'sanctum')->postJson("/api/agency/acces-support/{$id}/accorder")->assertStatus(409);

        // Plus de propriétaire actif : les administrateurs répondent
        $this->patron->forceFill(['actif' => false])->save();
        $id = $this->demander();
        Mail::assertSent(AccesSupportMail::class, fn ($m) => $m->hasTo($this->admin->email));
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/agency/acces-support/{$id}/accorder")->assertOk();
        $this->entrer()->assertOk();
    }

    #[Test]
    public function the_request_needs_a_reason_and_a_proposed_duration(): void
    {
        $this->actingAs($this->sa, 'sanctum')->postJson("/api/super-admin/agencies/{$this->agence->id}/acces", ['motif' => '', 'duree_heures' => 3])
            ->assertStatus(422)->assertJsonValidationErrors(['motif', 'duree_heures']);
        // Une agence n'a pas accès à la page du support
        $this->actingAs($this->patron, 'sanctum')->postJson("/api/super-admin/agencies/{$this->agence->id}/acces", ['motif' => 'Essai', 'duree_heures' => 1])->assertForbidden();
    }

    #[Test]
    public function the_super_admin_writes_to_the_owner_by_email(): void
    {
        $this->actingAs($this->sa, 'sanctum')->postJson("/api/super-admin/agencies/{$this->agence->id}/ecrire", ['sujet' => 'Votre abonnement', 'message' => "Bonjour,\nIl reste 5 jours."])
            ->assertOk();
        Mail::assertSent(MessageProprietaireMail::class, fn ($m) => $m->hasTo($this->patron->email) && $m->sujet === 'Votre abonnement');
        $this->assertTrue(ActivityLog::withoutGlobalScopes()->where('agency_id', $this->agence->id)->where('action', 'acces_support')->where('description', 'like', '%Votre abonnement%')->exists());
        $this->actingAs($this->sa, 'sanctum')->postJson("/api/super-admin/agencies/{$this->agence->id}/ecrire", ['sujet' => '', 'message' => ''])
            ->assertStatus(422)->assertJsonValidationErrors(['sujet', 'message']);
    }
}
