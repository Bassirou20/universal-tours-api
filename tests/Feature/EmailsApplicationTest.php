<?php

namespace Tests\Feature;

use App\Mail\AbonnementMail;
use App\Mail\ConfirmationAdresseMail;
use App\Mail\InvitationMembreMail;
use App\Mail\MessageClientMail;
use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\User;
use App\Services\SubscriptionService;
use App\Support\Tenant;
use App\Support\TexteMessage;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * E-mails de l'application : message d'une agence à son client (avec PDF), invitation
 * d'un membre, abonnement (fin d'essai, échéance, reçu) et confirmation d'adresse.
 */
class EmailsApplicationTest extends TestCase
{
    private Agency $agence;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        config(['app.frontend_url' => 'https://hironda.test']);

        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        $this->agence = Agency::create([
            'name' => 'Teranga Voyages ' . Str::random(4), 'slug' => 'teranga-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
            'phone' => '+221 33 111 22 33', 'email_contact' => 'contact@teranga.test',
        ]);
        $this->owner = User::create([
            'agency_id' => $this->agence->id, 'nom' => 'Sarr', 'prenom' => 'Fatou', 'email' => 'fatou-' . Str::lower(Str::random(10)) . '@test.local',
            'password' => Hash::make('password'), 'role' => User::ROLE_OWNER, 'actif' => true, 'email_verified_at' => now(),
        ]);
        $this->agence->update(['owner_id' => $this->owner->id]);
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function client(?string $email = 'moussa@client.test'): Client
    {
        Tenant::set($this->agence->id, false);
        $c = Client::create(['agency_id' => $this->agence->id, 'nom' => 'Ba', 'prenom' => 'Moussa', 'telephone' => '771234567', 'email' => $email]);
        Tenant::reset();

        return $c;
    }

    public function test_un_message_part_au_nom_de_l_agence_avec_la_facture_en_pdf(): void
    {
        Mail::fake();
        $client = $this->client();
        $this->actingAs($this->owner, 'sanctum');
        Tenant::set($this->agence->id, false);
        $f = Facture::create(['agency_id' => $this->agence->id, 'client_id' => $client->id, 'numero' => 'F-' . Str::random(6), 'date_facture' => now()->toDateString(),
            'montant_sous_total' => 100000, 'montant_taxes' => 0, 'montant_total' => 100000, 'statut' => 'emis']);
        Tenant::reset();

        $this->postJson("/api/clients/{$client->id}/email", [
            'sujet' => 'Votre facture', 'message' => "Bonjour Moussa,\n\nVoici votre *facture*.\n\nL'équipe",
            'pieces' => [['type' => 'facture', 'id' => $f->id]],
        ])->assertOk()->assertJsonPath('email', 'moussa@client.test');

        Mail::assertSent(MessageClientMail::class, function (MessageClientMail $m) use ($f) {
            $this->assertTrue($m->hasTo('moussa@client.test'));
            $this->assertTrue($m->hasFrom(config('mail.from.address'), "Fatou Sarr, {$this->agence->name}")); // celui qui l'écrit, faute de vente suivie
            $this->assertTrue($m->hasReplyTo($this->owner->email));
            $this->assertTrue($m->hasReplyTo('contact@teranga.test'));
            $this->assertTrue($m->hasSubject('Votre facture'));
            $this->assertCount(1, $m->pieces);
            $this->assertSame("Facture {$f->numero}.pdf", $m->pieces[0]['nom']);
            $this->assertStringStartsWith('%PDF', $m->pieces[0]['contenu']);
            $html = $m->render();
            $this->assertMatchesRegularExpression('#Voici votre <strong[^>]*>facture</strong>#', $html);
            $this->assertStringContainsString('+221 33 111 22 33', $html);
            $this->assertStringNotContainsString('77 579 96 01', $html);

            return true;
        });
    }

    public function test_sans_adresse_on_la_saisit_et_elle_peut_rester_sur_la_fiche(): void
    {
        Mail::fake();
        $client = $this->client(null);
        $this->actingAs($this->owner, 'sanctum');

        $this->postJson("/api/clients/{$client->id}/email", ['sujet' => 'Bonjour', 'message' => 'Un message'])
            ->assertStatus(422);
        Mail::assertNothingSent();

        $this->postJson("/api/clients/{$client->id}/email", ['sujet' => 'Bonjour', 'message' => 'Un message', 'email' => 'nouvelle@client.test', 'enregistrer' => true])
            ->assertOk();
        Mail::assertSent(MessageClientMail::class, fn ($m) => $m->hasTo('nouvelle@client.test'));
        $this->assertSame('nouvelle@client.test', $client->fresh()->email);
    }

    public function test_on_ne_joint_pas_la_facture_d_une_autre_agence(): void
    {
        Mail::fake();
        $client = $this->client();
        $autre = Agency::create(['name' => 'Autre ' . Str::random(4), 'slug' => 'autre-' . Str::lower(Str::random(8)), 'ref_prefix' => 'Z' . strtoupper(Str::random(2)),
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        Tenant::set($autre->id, false);
        $f = Facture::create(['agency_id' => $autre->id, 'numero' => 'F-' . Str::random(6), 'date_facture' => now()->toDateString(),
            'montant_sous_total' => 5000, 'montant_taxes' => 0, 'montant_total' => 5000, 'statut' => 'emis']);
        Tenant::reset();

        $this->actingAs($this->owner, 'sanctum');
        $this->postJson("/api/clients/{$client->id}/email", ['sujet' => 'x', 'message' => 'y', 'pieces' => [['type' => 'facture', 'id' => $f->id]]])
            ->assertNotFound();
        Mail::assertNothingSent();
    }

    public function test_mise_en_forme_du_texte(): void
    {
        $html = TexteMessage::enHtml("Bonjour,\n\n*Référence* : AB-1\nMontant : _5 000 XOF_\n\n<script>x</script>");
        $this->assertStringContainsString('<strong>Référence</strong> : AB-1<br>', $html);
        $this->assertStringContainsString('<em>5 000 XOF</em>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertSame("Référence : AB-1", TexteMessage::enTexte('*Référence* : AB-1'));
    }

    public function test_un_nouveau_membre_recoit_son_invitation_et_choisit_son_mot_de_passe(): void
    {
        Mail::fake();
        $this->actingAs($this->owner, 'sanctum');
        $email = 'awa-' . Str::lower(Str::random(8)) . '@test.local';
        $r = $this->postJson('/api/users', ['nom' => 'Ndiaye', 'prenom' => 'Awa', 'email' => $email, 'role' => 'agent'])
            ->assertCreated()->assertJsonPath('invitation_envoyee', true);
        $this->assertNotEmpty($r->json('temp_password'));

        $url = null;
        Mail::assertSent(InvitationMembreMail::class, function (InvitationMembreMail $m) use ($email, &$url) {
            $url = $m->url;
            $html = $m->render();
            $this->assertTrue($m->hasTo($email));
            $this->assertStringContainsString("rejoignez l'équipe de {$this->agence->name}", $m->envelope()->subject);
            $this->assertStringContainsString('Fatou Sarr', $html);
            $this->assertStringContainsString('Agent', $html);
            $this->assertStringContainsString('3 jours', $html);

            return true;
        });
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('invitation', $q['cas']);

        // Toujours valable deux jours plus tard (au-delà de l'heure du lien « mot de passe oublié »)
        $this->travel(2)->days();
        $this->postJson('/api/password/reset', ['email' => $email, 'token' => $q['token'], 'password' => 'Choisi2026x', 'password_confirmation' => 'Choisi2026x'])
            ->assertOk();
        $u = User::where('email', $email)->first();
        $this->assertTrue(Hash::check('Choisi2026x', $u->password));
        $this->assertFalse((bool) $u->must_change_password);
    }

    public function test_une_reinitialisation_par_un_responsable_envoie_aussi_le_lien(): void
    {
        Mail::fake();
        $agent = User::create(['agency_id' => $this->agence->id, 'nom' => 'Diallo', 'prenom' => 'Ibou', 'email' => 'ibou-' . Str::lower(Str::random(8)) . '@test.local',
            'password' => Hash::make('password'), 'role' => User::ROLE_AGENT, 'actif' => true, 'email_verified_at' => now()]);
        $this->actingAs($this->owner, 'sanctum');

        $this->postJson("/api/users/{$agent->id}/reset-password")->assertOk()->assertJsonPath('lien_envoye', true);
        Mail::assertSent(InvitationMembreMail::class, fn (InvitationMembreMail $m) => $m->hasTo($agent->email)
            && $m->cas === InvitationMembreMail::REINITIALISATION
            && str_contains($m->render(), 'a réinitialisé le mot de passe'));
    }

    public function test_fin_d_essai_annoncee_une_seule_fois_puis_essai_termine(): void
    {
        Mail::fake();
        $this->agence->update(['status' => Agency::STATUS_TRIAL, 'plan' => Agency::PLAN_TRIAL, 'trial_ends_at' => now()->addDays(2), 'next_billing_at' => null]);

        $this->artisan('subscriptions:scan')->assertSuccessful();
        $this->artisan('subscriptions:scan')->assertSuccessful();
        // La base de test contient d'autres agences : on ne compte que les e-mails de celle-ci
        $this->assertSame(1, Mail::sent(AbonnementMail::class, fn ($m) => $m->agence->id === $this->agence->id)->count());
        Mail::assertSent(AbonnementMail::class, fn (AbonnementMail $m) => $m->hasTo($this->owner->email)
            && $m->cas === AbonnementMail::ESSAI_BIENTOT_FINI
            && str_contains($m->render(), 'Choisir ma formule'));

        $this->travel(3)->days();
        $this->artisan('subscriptions:scan')->assertSuccessful();
        Mail::assertSent(AbonnementMail::class, fn (AbonnementMail $m) => $m->cas === AbonnementMail::ESSAI_TERMINE);
    }

    public function test_echeance_retard_et_suspension_sont_envoyes_au_proprietaire(): void
    {
        Mail::fake();
        $this->agence->update(['next_billing_at' => now()->addDays(2)]);
        $this->artisan('subscriptions:scan')->assertSuccessful();
        Mail::assertSent(AbonnementMail::class, fn ($m) => $m->cas === AbonnementMail::ECHEANCE && $m->hasTo($this->owner->email));

        $this->travel(3)->days();
        $this->artisan('subscriptions:scan')->assertSuccessful();
        Mail::assertSent(AbonnementMail::class, fn ($m) => $m->cas === AbonnementMail::RETARD && str_contains($m->render(), 'sera suspendu'));

        $this->travel(8)->days();
        $this->artisan('subscriptions:scan')->assertSuccessful();
        Mail::assertSent(AbonnementMail::class, fn ($m) => $m->cas === AbonnementMail::SUSPENDU);
    }

    public function test_le_proprietaire_recoit_un_recu_apres_paiement(): void
    {
        Mail::fake();
        $p = SubscriptionService::createPendingPayment(agency: $this->agence, plan: 'pro', provider: 'fake');
        SubscriptionService::markPaidAndActivate($p);

        Mail::assertSent(AbonnementMail::class, function (AbonnementMail $m) use ($p) {
            $html = $m->render();
            $this->assertTrue($m->hasTo($this->owner->email));
            $this->assertSame(AbonnementMail::RECU, $m->cas);
            $this->assertStringContainsString('28 950', $html);
            $this->assertStringContainsString($p->reference, $html);
            $this->assertStringContainsString('aucun argent', $html);

            return true;
        });
    }

    public function test_redemander_la_confirmation_envoie_un_e_mail_dedie(): void
    {
        Mail::fake();
        $this->owner->update(['email_verified_at' => null]);
        $this->actingAs($this->owner, 'sanctum');

        $this->postJson('/api/email/resend-verification')->assertOk();
        Mail::assertSent(ConfirmationAdresseMail::class, fn ($m) => $m->hasTo($this->owner->email)
            && str_contains($m->render(), '/verify-email/'));
    }
}
