<?php

namespace Tests\Feature;

use App\Mail\DemoMail;
use App\Models\AccessRequest;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Démo vidéo : demandée sur le site, reçue par e-mail, ouverte seulement avec le lien personnel. */
class DemoTest extends TestCase
{
    private string $email;

    private string $video;

    protected function setUp(): void
    {
        parent::setUp();
        $this->email = 'demo-' . Str::lower(Str::random(10)) . '@example.test';
        $this->video = tempnam(sys_get_temp_dir(), 'demo');
        file_put_contents($this->video, str_repeat('0123456789', 100));
        config(['demo.video' => $this->video, 'app.frontend_url' => 'https://site.test']);
        $this->withServerVariables(['REMOTE_ADDR' => '10.' . rand(1, 250) . '.' . rand(1, 250) . '.' . rand(1, 250)]);
    }

    protected function tearDown(): void
    {
        @unlink($this->video);
        parent::tearDown();
    }

    private function demander(array $plus = [])
    {
        return $this->postJson('/api/demo', $plus + ['nom' => 'Awa Ndiaye', 'email' => $this->email, 'societe' => 'Kora Évasion']);
    }

    /** Le lien tel qu'il est dans l'e-mail. */
    private function jetonRecu(): string
    {
        $url = '';
        Mail::assertSent(DemoMail::class, function (DemoMail $m) use (&$url) {
            $url = $m->url;

            return $m->hasTo($this->email);
        });

        return Str::afterLast($url, '/');
    }

    #[Test]
    public function la_demande_envoie_un_lien_qui_ouvre_la_video(): void
    {
        Mail::fake();
        $admin = User::create([
            'nom' => 'Admin', 'prenom' => 'Test', 'email' => 'sa-' . Str::lower(Str::random(10)) . '@test.local',
            'password' => Hash::make('password'), 'role' => User::ROLE_SUPER_ADMIN, 'actif' => true,
        ]);

        $this->demander(['telephone' => '770000000'])->assertStatus(201)->assertJsonPath('email', $this->email);
        $jeton = $this->jetonRecu();

        $d = AccessRequest::where('email', $this->email)->sole();
        $this->assertSame(AccessRequest::TYPE_DEMO, $d->type);
        $this->assertNotNull($d->demo_envoyee_le);
        $this->assertSame(hash('sha256', $jeton), $d->demo_token_hash, "Seule l'empreinte est enregistrée.");
        $alerte = Notification::withoutGlobalScopes()->where('user_id', $admin->id)->where('type', 'access_request')->sole();
        $this->assertSame('Démo demandée, Awa Ndiaye', $alerte->title);
        $this->assertStringContainsString('Kora Évasion', $alerte->body);
        $this->assertStringNotContainsString($jeton, json_encode($alerte));

        $this->getJson("/api/demo/{$jeton}")->assertOk()->assertJsonPath('nom', 'Awa Ndiaye')->assertJsonMissingPath('email');
        $this->get("/api/demo/{$jeton}/video")->assertOk()->assertHeader('Content-Type', 'video/mp4')->assertHeader('Accept-Ranges', 'bytes');
        $morceau = $this->get("/api/demo/{$jeton}/video", ['Range' => 'bytes=10-14'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 10-14/1000');
        $this->assertSame('01234', $morceau->streamedContent());
    }

    #[Test]
    public function l_e_mail_contient_le_lien_la_duree_et_la_signature(): void
    {
        Mail::fake();
        $this->demander()->assertStatus(201);
        $jeton = $this->jetonRecu();
        $mail = new DemoMail(AccessRequest::where('email', $this->email)->sole(), "https://site.test/demo/{$jeton}");
        $html = $mail->render();

        $this->assertSame("Votre démo d'Hironda en vidéo", $mail->envelope()->subject);
        foreach (["https://site.test/demo/{$jeton}", 'https://site.test/signup', 'Bonjour Awa Ndiaye', config('demo.duree'), '30 jours', config('billing.trial_days') . ' jours gratuits', 'class="signature"'] as $texte) {
            $this->assertStringContainsString($texte, $html);
        }
    }

    #[Test]
    public function sans_le_bon_lien_la_video_reste_fermee(): void
    {
        Mail::fake();
        $this->demander()->assertStatus(201);
        $jeton = $this->jetonRecu();

        foreach ([Str::random(43), 'abc', $jeton . 'x'] as $faux) {
            $this->getJson("/api/demo/{$faux}")->assertStatus(404)->assertJsonPath('code', 'introuvable');
            $this->getJson("/api/demo/{$faux}/video")->assertStatus(404);
        }
        $this->travel(31)->days();
        $this->getJson("/api/demo/{$jeton}")->assertStatus(410)->assertJsonPath('code', 'expire');
        $this->getJson("/api/demo/{$jeton}/video")->assertStatus(410);
    }

    #[Test]
    public function le_formulaire_refuse_les_liens_les_robots_et_les_rafales(): void
    {
        Mail::fake();
        $this->demander(['nom' => '[Cliquez](https://mauvais.test)'])->assertStatus(422)->assertJsonValidationErrors('nom');
        $this->demander(['email' => 'pas une adresse'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->demander(['site' => 'https://robot.test'])->assertStatus(201);
        Mail::assertNothingSent();
        $this->assertSame(0, AccessRequest::where('email', $this->email)->count());

        foreach (range(1, 4) as $n) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.99.{$n}." . rand(1, 250)]);
            $this->demander()->assertStatus($n <= 3 ? 201 : 429);
        }
        Mail::assertSent(DemoMail::class, 3);
    }

    #[Test]
    public function un_e_mail_non_parti_est_dit_clairement(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp'));
        $this->demander()->assertStatus(502)->assertJsonFragment(['message' => "Votre demande est enregistrée, mais l'e-mail n'est pas parti. Réessayez dans quelques minutes, ou écrivez-nous sur WhatsApp."]);
        $this->assertNull(AccessRequest::where('email', $this->email)->sole()->demo_envoyee_le);
    }

    #[Test]
    public function sans_fichier_video_le_message_est_clair(): void
    {
        Mail::fake();
        $this->demander()->assertStatus(201);
        $jeton = $this->jetonRecu();
        config(['demo.video' => $this->video . '-absent']);
        $this->getJson("/api/demo/{$jeton}/video")->assertStatus(503)->assertJsonPath('code', 'indisponible');
    }
}
