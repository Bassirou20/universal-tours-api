<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Notification;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pilotage de la plateforme par le super-admin : liste paginée avec alertes,
 * MRR juste (abonnements échus comptés à part), réactivation d'un essai,
 * annonces limitées aux agences hors corbeille.
 */
class SuperAdminPlatformTest extends TestCase
{
    private User $superAdmin;
    private string $tag;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Mail::fake();
        $this->tag = 'SATest' . Str::upper(Str::random(5));
        $this->superAdmin = $this->user(null, User::ROLE_SUPER_ADMIN);
        $this->actingAs($this->superAdmin, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(array $o = []): Agency
    {
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        return Agency::create(array_merge([
            'name' => $this->tag . ' ' . Str::random(4), 'slug' => Str::lower($this->tag . '-' . Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ], $o));
    }

    private function user(?int $agencyId, string $role): User
    {
        return User::create([
            'agency_id' => $agencyId, 'nom' => 'Test', 'prenom' => ucfirst($role), 'role' => $role, 'actif' => true,
            'email' => 'sa-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_list_is_paginated_with_counts_and_alerts(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->agence();
        }
        $enRetard = $this->agence(['next_billing_at' => now()->subDays(20)]);
        $essai = $this->agence(['plan' => Agency::PLAN_TRIAL, 'status' => Agency::STATUS_TRIAL, 'next_billing_at' => null, 'trial_ends_at' => now()->addDays(2)]);

        $res = $this->getJson('/api/super-admin/agencies?per_page=2&search=' . $this->tag)->assertOk();
        $this->assertSame(5, $res->json('total'));
        $this->assertSame(3, $res->json('last_page'), 'Les agences au-delà de la première page restent accessibles.');
        $this->assertSame(4, $res->json('counts.active'));
        $this->assertSame(1, $res->json('counts.trial'));
        $this->assertSame(1, $res->json('alertes.echeance'));
        $this->assertSame(1, $res->json('alertes.essai'));
        $this->assertArrayHasKey('reservations_30j', $res->json('data.0.stats'));

        $filtre = $this->getJson('/api/super-admin/agencies?alerte=echeance&search=' . $this->tag)->assertOk();
        $this->assertSame([$enRetard->id], array_column($filtre->json('data'), 'id'));
        $this->assertSame('echeance_depassee', $filtre->json('data.0.alertes.0.code'));

        $this->getJson('/api/super-admin/agencies?alerte=essai&search=' . $this->tag)
            ->assertOk()->assertJsonPath('data.0.id', $essai->id)->assertJsonPath('data.0.alertes.0.code', 'essai_fin');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function mrr_only_counts_up_to_date_subscriptions(): void
    {
        $avant = $this->getJson('/api/super-admin/revenue')->assertOk()->json();
        $prix = (int) config('billing.plans.standard');

        $this->agence(); // à jour
        $this->agence(['next_billing_at' => now()->subDays(60)]); // échue au-delà de la grâce

        $apres = $this->getJson('/api/super-admin/revenue')->assertOk()->json();
        $this->assertSame($avant['mrr'] + $prix, $apres['mrr']);
        $this->assertSame($avant['mrr_a_risque'] + $prix, $apres['mrr_a_risque']);

        $this->getJson('/api/super-admin/stats')->assertOk()
            ->assertJsonPath('abonnements.mrr', $apres['mrr'])
            ->assertJsonStructure(['agences' => ['par_statut'], 'a_surveiller' => ['essai', 'echeance', 'inactive'], 'series']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reactivating_a_suspended_trial_returns_it_to_trial(): void
    {
        $a = $this->agence(['plan' => Agency::PLAN_TRIAL, 'status' => Agency::STATUS_SUSPENDED, 'next_billing_at' => null]);
        $this->patchJson("/api/super-admin/agencies/{$a->id}/suspend")->assertOk();
        $this->assertSame(Agency::STATUS_TRIAL, $a->fresh()->status, 'Pas d’accès payant offert à la réactivation.');

        $p = $this->agence(['status' => Agency::STATUS_SUSPENDED]);
        $this->patchJson("/api/super-admin/agencies/{$p->id}/suspend")->assertOk();
        $this->assertSame(Agency::STATUS_ACTIVE, $p->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function agency_details_edit_and_manual_payment(): void
    {
        $a = $this->agence(['next_billing_at' => now()->subDays(3)]);
        $owner = $this->user($a->id, User::ROLE_OWNER);
        $a->update(['owner_id' => $owner->id]);

        // Liste et fiche exposent le propriétaire (nécessaire à « Mot de passe »)
        $this->getJson('/api/super-admin/agencies?search=' . urlencode($a->name))->assertOk()->assertJsonPath('data.0.owner.email', $owner->email);
        $this->getJson("/api/super-admin/agencies/{$a->id}")->assertOk()->assertJsonPath('owner.email', $owner->email);

        $this->patchJson("/api/super-admin/agencies/{$a->id}", ['name' => $this->tag . ' Renommée', 'phone' => '+221 77 000 00 00'])
            ->assertOk();
        $this->assertSame('+221 77 000 00 00', $a->fresh()->phone);

        $this->postJson("/api/super-admin/agencies/{$a->id}/extend", ['plan' => 'pro', 'months' => 3, 'amount' => 140000, 'note' => 'Virement'])
            ->assertOk();
        $a->refresh();
        $this->assertSame('pro', $a->plan);
        $this->assertTrue($a->next_billing_at->gt(now()->addMonths(2)), 'Échéance dépassée : on repart d’aujourd’hui.');
        $this->assertSame(140000, (int) SubscriptionPayment::where('agency_id', $a->id)->value('amount'));

        $a->delete();
        $this->getJson("/api/super-admin/agencies/{$a->id}")->assertOk()
            ->assertJsonPath('id', $a->id)
            ->assertJsonPath('limites.users_actifs', 1)
            ->assertJsonCount(1, 'recent_payments');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function announcements_skip_agencies_in_the_trash_and_appear_in_history(): void
    {
        $vivante = $this->agence();
        $ownerVivant = $this->user($vivante->id, User::ROLE_OWNER);
        $supprimee = $this->agence();
        $ownerSupprime = $this->user($supprimee->id, User::ROLE_OWNER);
        $supprimee->delete();

        $titre = 'Annonce ' . $this->tag;
        $this->postJson('/api/super-admin/announcements', ['title' => $titre, 'body' => 'Maintenance samedi.', 'send_email' => true])
            ->assertOk();

        $this->assertTrue(Notification::withoutGlobalScopes()->where('user_id', $ownerVivant->id)->where('title', $titre)->exists());
        $this->assertFalse(Notification::withoutGlobalScopes()->where('user_id', $ownerSupprime->id)->exists(), 'Pas d’annonce pour une agence dans la corbeille.');
        Mail::assertNotSent(\App\Mail\PlatformAnnouncementMail::class, fn ($m) => $m->hasTo($ownerSupprime->email));

        $hist = collect($this->getJson('/api/super-admin/announcements')->assertOk()->json('historique'));
        $ligne = $hist->firstWhere('title', $titre);
        $this->assertNotNull($ligne);
        $this->assertGreaterThanOrEqual(1, $ligne['destinataires']);
        $this->assertSame(0, $ligne['lues']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function only_the_super_admin_can_reach_the_platform(): void
    {
        $a = $this->agence();
        $this->actingAs($this->user($a->id, User::ROLE_OWNER), 'sanctum');
        $this->getJson('/api/super-admin/stats')->assertForbidden();
        $this->getJson('/api/super-admin/announcements')->assertForbidden();
        $this->getJson('/api/super-admin/agencies')->assertForbidden();
    }
}
