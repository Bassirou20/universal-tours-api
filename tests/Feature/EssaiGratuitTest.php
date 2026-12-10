<?php

namespace Tests\Feature;

use App\Mail\WelcomeAgencyMail;
use App\Models\Agency;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Essai gratuit : une agence qui s'inscrit reçoit 20 jours (config billing.trial_days),
 * et l'e-mail de bienvenue annonce la même durée.
 */
class EssaiGratuitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    public function test_la_duree_d_essai_est_de_20_jours(): void
    {
        $this->assertSame(20, (int) config('billing.trial_days'));
    }

    public function test_une_agence_inscrite_recoit_20_jours_d_essai(): void
    {
        $email = 'essai-' . Str::lower(Str::random(10)) . '@test.local';
        $avant = now();

        $this->postJson('/api/signup', [
            'agency_name'                 => 'Essai Voyages ' . Str::random(4),
            'phone'                       => '+221 77 000 00 00',
            'address'                     => 'Dakar',
            'owner_email'                 => $email,
            'owner_prenom'                => 'Awa',
            'owner_nom'                   => 'Test',
            'owner_password'              => 'MotDePasse1',
            'owner_password_confirmation' => 'MotDePasse1',
            'terms_accepted'              => true,
        ])->assertStatus(201);

        $agence = Agency::findOrFail(User::where('email', $email)->value('agency_id'));
        $this->assertSame(Agency::STATUS_TRIAL, $agence->status);
        $this->assertSame(Agency::PLAN_TRIAL, $agence->plan);
        // 20 jours à partir de l'inscription (à la minute près)
        $this->assertEqualsWithDelta($avant->copy()->addDays(20)->timestamp, $agence->trial_ends_at->timestamp, 60);
    }

    public function test_l_email_de_bienvenue_annonce_20_jours(): void
    {
        $agence = new Agency(['name' => 'Essai Voyages', 'trial_ends_at' => now()->addDays(20)]);
        $user = new User(['prenom' => 'Awa', 'nom' => 'Test', 'email' => 'awa@test.local']);

        $contenu = (new WelcomeAgencyMail($agence, $user, 'jeton-exemple'))->render();

        $this->assertStringContainsString("20 jours d'essai gratuit", html_entity_decode(strip_tags($contenu), ENT_QUOTES));
        $this->assertStringNotContainsString('14 jours', $contenu);
    }
}
