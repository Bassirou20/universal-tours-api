<?php

namespace Tests\Feature;

use App\Mail\AbonnementMail;
use App\Models\Agency;
use App\Models\Notification;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Fin d'abonnement : le propriétaire est prévenu par e-mail 5 jours avant, la veille et le jour même. */
class RappelsAbonnementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(array $champs): array
    {
        do {
            $p = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $a = Agency::create($champs + ['name' => 'Rappel ' . Str::random(4), 'slug' => 'rappel-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'phone' => '338000000']);
        $owner = User::create(['agency_id' => $a->id, 'nom' => 'Ndiaye', 'prenom' => 'Awa', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password')]);
        $a->forceFill(['owner_id' => $owner->id])->save();

        return [$a, $owner];
    }

    private function scanner(Agency $a, string $jour): void
    {
        Carbon::setTestNow(Carbon::parse("{$jour} 08:00:00"));
        $this->artisan('subscriptions:scan', ['--agence' => $a->slug])->assertSuccessful();
    }

    /** Les e-mails d'abonnement reçus par le propriétaire, dans l'ordre. */
    private function recus(User $owner): array
    {
        return Mail::sent(AbonnementMail::class, fn (AbonnementMail $m) => $m->hasTo($owner->email))
            ->map(fn (AbonnementMail $m) => [$m->cas, $m->jours])->values()->all();
    }

    #[Test]
    public function the_owner_is_reminded_five_days_before_the_day_before_and_on_the_day(): void
    {
        [$a, $owner] = $this->agence(['plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => Carbon::parse('2027-03-20 18:00:00')]);

        foreach (['2027-03-14', '2027-03-15', '2027-03-15', '2027-03-16', '2027-03-17', '2027-03-18', '2027-03-19', '2027-03-19', '2027-03-20', '2027-03-20'] as $jour) {
            $this->scanner($a, $jour);
        }
        // J-6 rien ; J-5 une fois ; J-4 à J-2 rien de plus ; la veille ; le jour même, une fois chaque
        $this->assertSame([[AbonnementMail::ECHEANCE, 5], [AbonnementMail::ECHEANCE, 1], [AbonnementMail::ECHEANCE, 0]], $this->recus($owner));
        $this->assertSame(3, Notification::where('agency_id', $a->id)->where('type', 'subscription_reminder')->count());
        $this->assertSame(Agency::STATUS_ACTIVE, $a->fresh()->status);

        $sujets = Mail::sent(AbonnementMail::class)->map(fn (AbonnementMail $m) => $m->envelope()->subject)->values()->all();
        $this->assertSame([
            'Votre abonnement Hironda se termine dans 5 jours, le 20 mars 2027 : pensez à le prolonger',
            'Votre abonnement Hironda se termine demain : pensez à le prolonger',
            "Votre abonnement Hironda se termine aujourd'hui : pensez à le prolonger",
        ], $sujets);
        $html = Mail::sent(AbonnementMail::class)->last()->render();
        $this->assertStringContainsString('Prolonger mon abonnement', $html);
        $this->assertStringContainsString('27 mars 2027', $html); // la date de suspension

        // Le lendemain : l'abonnement passe en retard, et le retard est dit une fois
        $this->scanner($a, '2027-03-21');
        $this->scanner($a, '2027-03-22');
        $this->assertSame(Agency::STATUS_PAST_DUE, $a->fresh()->status);
        $this->assertSame([AbonnementMail::RETARD, null], $this->recus($owner)[3]);
        $this->assertCount(4, $this->recus($owner));
    }

    #[Test]
    public function a_missed_morning_still_sends_the_first_reminder_and_a_renewal_starts_again(): void
    {
        [$a, $owner] = $this->agence(['plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => Carbon::parse('2027-03-20 00:00:00')]);

        // Le serveur ne tourne qu'à partir de J-3 : le premier rappel part quand même
        $this->scanner($a, '2027-03-17');
        $this->assertSame([[AbonnementMail::ECHEANCE, 3]], $this->recus($owner));

        // Fin à minuit : le jour même, le rappel part et l'abonnement passe en retard sans second e-mail
        $this->scanner($a, '2027-03-20');
        $this->assertSame(Agency::STATUS_PAST_DUE, $a->fresh()->status);
        $this->assertSame([[AbonnementMail::ECHEANCE, 3], [AbonnementMail::ECHEANCE, 0]], $this->recus($owner));

        // Il prolonge : l'échéance suivante a de nouveau ses rappels
        $a->refresh()->forceFill(['status' => Agency::STATUS_ACTIVE, 'next_billing_at' => Carbon::parse('2027-04-20 00:00:00')])->save();
        $this->scanner($a, '2027-04-15');
        $this->assertSame([AbonnementMail::ECHEANCE, 5], $this->recus($owner)[2]);
    }

    #[Test]
    public function the_free_trial_is_reminded_the_same_way(): void
    {
        [$a, $owner] = $this->agence(['plan' => Agency::PLAN_TRIAL, 'status' => Agency::STATUS_TRIAL, 'trial_ends_at' => Carbon::parse('2027-03-20 12:00:00')]);

        foreach (['2027-03-15', '2027-03-16', '2027-03-19', '2027-03-20', '2027-03-21', '2027-03-22'] as $jour) {
            $this->scanner($a, $jour);
        }
        $this->assertSame([[AbonnementMail::ESSAI_BIENTOT_FINI, 5], [AbonnementMail::ESSAI_BIENTOT_FINI, 1], [AbonnementMail::ESSAI_BIENTOT_FINI, 0]], $this->recus($owner));
        $this->assertSame("Votre essai Hironda se termine aujourd'hui", Mail::sent(AbonnementMail::class)->last()->envelope()->subject);
        $this->assertStringContainsString("aujourd'hui", Mail::sent(AbonnementMail::class)->last()->render());
    }
}
