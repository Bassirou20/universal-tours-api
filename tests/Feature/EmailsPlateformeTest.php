<?php

namespace Tests\Feature;

use App\Mail\LienSuiviMail;
use App\Mail\PlatformAnnouncementMail;
use App\Mail\WelcomeAgencyMail;
use App\Models\Agency;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * E-mails de la plateforme : signature Hironda (logo, téléphones, site) et
 * e-mail « Mot de passe oublié » qui mène à la page du site.
 */
class EmailsPlateformeTest extends TestCase
{
    private Agency $agency;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        config(['app.contact.telephones' => '71 196 36 17 / 77 579 96 01', 'app.contact.email' => 'contact@hironda.com', 'app.contact.whatsapp' => '+221 71 196 36 17']);

        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        $this->agency = Agency::create([
            'name' => 'Agence Mail ' . Str::random(4), 'slug' => 'agence-mail-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
            'phone' => '+221 33 000 00 00',
        ]);
        $this->owner = User::create([
            'agency_id' => $this->agency->id, 'nom' => 'Diop', 'prenom' => 'Awa', 'email' => 'awa-' . Str::lower(Str::random(10)) . '@test.local',
            'password' => Hash::make('password'), 'role' => User::ROLE_OWNER, 'actif' => true,
        ]);
    }

    private function signee(string $html): void
    {
        $this->assertStringContainsString('class="signature"', $html);
        $this->assertStringContainsString('/email/hironda-oiseau.png', $html);
        $this->assertStringContainsString('href="tel:+221711963617"', $html);
        $this->assertStringContainsString('href="tel:+221775799601"', $html);
        $this->assertStringContainsString('77 579 96 01', $html);
        $this->assertStringContainsString('mailto:contact@hironda.com', $html);
        $this->assertStringContainsString('href="https://wa.me/221711963617"', $html);
    }

    public function test_mot_de_passe_oublie_envoie_un_lien_vers_la_page_du_site(): void
    {
        Notification::fake();

        $this->postJson('/api/password/forget', ['email' => $this->owner->email])->assertOk();

        Notification::assertSentTo($this->owner, ResetPassword::class, function (ResetPassword $n) {
            $mail = $n->toMail($this->owner);
            $html = (string) $mail->render();
            $site = rtrim(config('app.frontend_url'), '/');

            $this->assertSame('Choisir un nouveau mot de passe', $mail->subject);
            $this->assertStringContainsString($site . '/reset-password?token=' . $n->token, $html);
            $this->assertStringContainsString(urlencode($this->owner->email), $html);
            $this->assertStringContainsString('Bonjour Awa', $html);
            $this->signee($html);

            return true;
        });
    }

    public function test_le_lien_recu_permet_de_changer_le_mot_de_passe(): void
    {
        Notification::fake();
        $this->postJson('/api/password/forget', ['email' => $this->owner->email])->assertOk();

        $jeton = null;
        Notification::assertSentTo($this->owner, ResetPassword::class, function (ResetPassword $n) use (&$jeton) {
            $jeton = $n->token;

            return true;
        });

        $this->postJson('/api/password/reset', [
            'email' => $this->owner->email, 'token' => $jeton,
            'password' => 'Nouveau2026x', 'password_confirmation' => 'Nouveau2026x',
        ])->assertOk();
        $this->assertTrue(Hash::check('Nouveau2026x', $this->owner->fresh()->password));
    }

    public function test_bienvenue_et_annonces_portent_la_signature(): void
    {
        $this->signee((new WelcomeAgencyMail($this->agency, $this->owner, 'jeton'))->render());
        $this->signee((new PlatformAnnouncementMail('Nouveauté', 'Un **texte**.'))->render());
    }

    public function test_le_mail_aux_clients_d_une_agence_garde_la_signature_de_l_agence(): void
    {
        $html = (new LienSuiviMail($this->agency, 'Moussa', 'REF-1', 'https://exemple.test/suivi/x'))->render();

        $this->assertStringContainsString($this->agency->name, $html);
        $this->assertStringContainsString('+221 33 000 00 00', $html);
        $this->assertStringNotContainsString('77 579 96 01', $html);
    }
}
