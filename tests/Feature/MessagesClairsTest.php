<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Notification;
use App\Models\User;
use App\Support\ErreurClaire;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Ce que l'agence lit quand quelque chose échoue : la vraie cause, en français, et quoi faire. */
class MessagesClairsTest extends TestCase
{
    private Agency $agence;
    private User $owner;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $this->agence = Agency::create(['name' => 'Clair', 'slug' => 'clair-' . Str::lower(Str::random(8)), 'ref_prefix' => $p,
            'plan' => Agency::PLAN_PREMIUM, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $mk = fn (string $role) => User::create(['agency_id' => $this->agence->id, 'nom' => 'Ba', 'prenom' => ucfirst($role), 'role' => $role, 'actif' => true,
            'email' => $role . '-' . Str::lower(Str::random(8)) . '@test.local', 'password' => Hash::make('password'), 'email_verified_at' => now()]);
        $this->owner = $mk(User::ROLE_OWNER);
        $this->agent = $mk(User::ROLE_AGENT);
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    #[Test]
    public function une_erreur_sql_ne_montre_jamais_la_requete(): void
    {
        Route::get('/api/_essai-sql', fn () => DB::select('select colonne_absente from users'));

        config(['app.debug' => false]);
        $r = $this->getJson('/api/_essai-sql')->assertStatus(500)->assertJsonPath('code', 'server_error')
            ->assertJsonMissingPath('detail')->assertJsonMissingPath('exception');
        $this->assertStringContainsString("Le problème vient d'Hironda", $r->json('message'));
        $this->assertStringContainsString($r->json('reference'), $r->json('message'), 'Le code à nous donner est dans la phrase.');
        $this->assertStringNotContainsString('SQLSTATE', $r->getContent());
        $this->assertStringNotContainsString('colonne_absente', $r->getContent());

        // En développement, le détail est à part : jamais dans le message affiché
        config(['app.debug' => true]);
        $d = $this->getJson('/api/_essai-sql')->assertStatus(500);
        $this->assertStringNotContainsString('SQLSTATE', $d->json('message'));
        $this->assertStringContainsString('colonne_absente', $d->json('detail'));
        $this->assertSame($r->json('reference'), $d->json('reference'), 'Le même problème donne le même code.');
    }

    #[Test]
    public function les_erreurs_connues_de_la_base_disent_la_cause(): void
    {
        $sql = function (int $code): array {
            $pdo = new \PDOException('SQLSTATE[HY000]: détail technique', 0);
            $pdo->errorInfo = ['HY000', $code, 'détail technique'];

            return ErreurClaire::pour(new QueryException('mysql', 'insert into x', [], $pdo));
        };
        foreach ([1062 => [409, 'existe déjà'], 1451 => [409, "utilisé dans d'autres fiches"], 1213 => [409, 'au même moment'],
            1406 => [422, 'trop long'], 1264 => [422, 'trop grand'], 2006 => [503, 'une ou deux minutes'], 1054 => [500, "vient d'Hironda"]] as $code => [$status, $texte]) {
            $e = $sql($code);
            $this->assertSame($status, $e['status'], "Code {$code}");
            $this->assertStringContainsString($texte, $e['message']);
            $this->assertStringNotContainsString('SQLSTATE', $e['message']);
        }
    }

    #[Test]
    public function ce_qui_manque_et_ce_qui_est_interdit_sont_nommes(): void
    {
        $this->getJson('/api/reservations/999999999')->assertNotFound()
            ->assertJsonPath('message', "Cette réservation n'existe plus : elle a peut-être été supprimée. Rechargez la liste pour voir ce qui est à jour.");
        $this->getJson('/api/clients/999999999')->assertNotFound()
            ->assertJsonPath('message', "Ce client n'existe plus : il a peut-être été supprimé. Rechargez la liste pour voir ce qui est à jour.");
        $this->assertStringNotContainsString('route', (string) $this->getJson('/api/adresse-qui-n-existe-pas')->assertNotFound()->json('message'));

        $this->actingAs($this->agent, 'sanctum');
        $refus = $this->getJson('/api/users')->assertForbidden()->json('message');
        $this->assertStringContainsString("n'a pas le droit", $refus);

        $attente = ErreurClaire::pour(new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => 42]));
        $this->assertSame("Trop d'essais à la suite. Attendez 42 secondes, puis réessayez.", $attente['message']);
        $this->assertSame('42', $attente['headers']['Retry-After']);
    }

    #[Test]
    public function un_champ_mal_rempli_est_nomme_en_francais(): void
    {
        $r = $this->postJson('/api/clients', ['nom' => '', 'email' => 'pas-un-email'])->assertStatus(422);
        $this->assertSame('Remplissez « Nom ».', $r->json('errors.nom.0'));
        $this->assertStringContainsString("cette adresse e-mail n'est pas valide", $r->json('errors.email.0'));

        $v = validator(
            ['voyageurs' => [['nom' => 'A'], ['nom' => '']], 'date_debut' => '2026-12-20', 'date_fin' => '2026-12-01'],
            ['voyageurs.*.nom' => 'required', 'date_fin' => 'after_or_equal:date_debut'],
        );
        $this->assertSame(['Remplissez « Nom (voyageur 2) ».'], $v->errors()->get('voyageurs.1.nom'));
        $this->assertSame(['« Date de fin » ne peut pas être avant « Date de début ».'], $v->errors()->get('date_fin'));
    }

    /** Chaque règle de Laravel a sa traduction : aucun message anglais ne peut s'afficher. */
    #[Test]
    public function aucune_regle_n_est_restee_en_anglais(): void
    {
        $anglais = require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php');
        $francais = require base_path('lang/fr/validation.php');
        $this->assertSame([], array_values(array_diff(array_keys($anglais), array_keys($francais))));
        foreach ($anglais as $cle => $texte) {
            if (is_array($texte) && ! in_array($cle, ['custom', 'attributes'], true)) {
                $this->assertSame([], array_values(array_diff(array_keys($texte), array_keys($francais[$cle]))), $cle);
            }
        }
    }

    #[Test]
    public function une_notification_dit_qui_quoi_et_ce_qu_il_reste_a_faire(): void
    {
        Tenant::set($this->agence->id, false);
        $client = Client::create(['agency_id' => $this->agence->id, 'nom' => 'Sarr', 'prenom' => 'Fatou']);
        Tenant::reset();

        $v = $this->postJson('/api/demandes-visa', ['client_id' => $client->id, 'pays_destination' => 'France', 'frais_consulaires' => 60000,
            'demandeurs' => [['nom' => 'Sarr', 'prenom' => 'Fatou']]])->assertSuccessful()->json();
        $n = fn (string $type) => Notification::withoutGlobalScopes()->where('user_id', $this->agent->id)->where('type', $type)->latest('id')->first();
        $this->assertSame('Nouvelle demande de visa : Fatou Sarr', $n('visa_created')->title);
        $this->assertStringContainsString('France, 1 demandeur.', $n('visa_created')->body);

        $id = $v['id'] ?? $v['data']['id'];
        $demandeur = DB::table('demandes_visa_demandeurs')->where('demande_visa_id', $id)->value('id');
        $this->patchJson("/api/demandes-visa/{$id}/demandeurs/{$demandeur}/decision", ['decision' => 'refuse', 'motif_refus' => 'Relevé bancaire trop ancien'])->assertOk();
        $this->assertStringContainsString('Motif : Relevé bancaire trop ancien. Prévenez le client.', $n('visa_refused')->body);

        // Aucune notification ne sort avec deux points finaux ni une phrase vide
        foreach (Notification::withoutGlobalScopes()->where('agency_id', $this->agence->id)->pluck('body') as $texte) {
            $this->assertDoesNotMatchRegularExpression('/\.\.|\s,|\s{2,}/', (string) $texte);
        }
    }
}
