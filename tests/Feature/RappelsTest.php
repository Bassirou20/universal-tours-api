<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\DemandeVisa;
use App\Models\Facture;
use App\Models\Notification;
use App\Models\Reservation;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Rappels avant les départs : reste à payer, passeports, devis, visas, clients de
 * l'an dernier ; page /api/rappels et notification quotidienne sans répétition.
 */
class RappelsTest extends TestCase
{
    private Agency $agence;
    private User $owner;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        [$this->agence, $this->owner, $this->agent] = $this->agence();
        Tenant::set($this->agence->id, false);
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(): array
    {
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $a = Agency::create([
            'name' => 'Rappels ' . Str::random(4), 'slug' => 'rappels-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $mk = fn (string $role) => User::create([
            'agency_id' => $a->id, 'nom' => ucfirst($role), 'prenom' => 'Test', 'role' => $role, 'actif' => true,
            'email' => $role . '-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);

        return [$a, $mk(User::ROLE_OWNER), $mk(User::ROLE_AGENT)];
    }

    private function client(string $prenom, string $nom, array $o = []): Client
    {
        return Client::create(array_merge(['agency_id' => $this->agence->id, 'prenom' => $prenom, 'nom' => $nom, 'telephone' => '77' . random_int(1000000, 9999999)], $o));
    }

    /** Hôtel du jour +$dans au jour +$retour, facturé $total dont $paye reçus. */
    private function hotel(Client $c, int $dans, int $retour, float $total = 0, float $paye = 0, string $statut = Reservation::STATUT_CONFIRME): Reservation
    {
        $r = Reservation::create(['agency_id' => $this->agence->id, 'client_id' => $c->id, 'type' => Reservation::TYPE_HOTEL,
            'reference' => 'RAP-' . Str::random(6), 'statut' => $statut, 'montant_total' => $total]);
        $r->hotelDetails()->create(['agency_id' => $this->agence->id, 'etablissement' => 'Hôtel Teranga',
            'date_arrivee' => now()->addDays($dans)->toDateString(), 'date_depart' => now()->addDays($retour)->toDateString()]);
        if ($total > 0) {
            $f = Facture::create(['agency_id' => $this->agence->id, 'reservation_id' => $r->id, 'numero' => 'F-' . Str::random(8),
                'date_facture' => now()->toDateString(), 'montant_sous_total' => $total, 'montant_taxes' => 0,
                'montant_total' => $total, 'statut' => $statut === Reservation::STATUT_EN_ATTENTE ? 'brouillon' : 'emis']);
            if ($paye > 0) {
                $f->paiements()->create(['agency_id' => $this->agence->id, 'montant' => $paye, 'mode_paiement' => 'especes',
                    'date_paiement' => now()->toDateString(), 'statut' => 'recu']);
            }
        }

        return $r;
    }

    /** Vol à la date donnée (créé à cette date, comme une vente de l'époque). */
    private function vol(Client $c, \Carbon\Carbon $date, string $statut = Reservation::STATUT_CONFIRME, ?\Carbon\Carbon $creeLe = null): Reservation
    {
        $r = Reservation::create(['agency_id' => $this->agence->id, 'client_id' => $c->id, 'type' => Reservation::TYPE_BILLET_AVION,
            'reference' => 'VOL-' . Str::random(6), 'statut' => $statut, 'montant_total' => 450000]);
        $r->flightDetails()->create(['agency_id' => $this->agence->id, 'ville_depart' => 'Dakar', 'ville_arrivee' => 'Djeddah',
            'date_depart' => $date->toDateString(), 'compagnie' => 'Air Sénégal']);
        $r->forceFill(['created_at' => $creeLe ?? $date])->saveQuietly();

        return $r;
    }

    private function rappels(?User $u = null): array
    {
        Tenant::reset();
        $this->actingAs($u ?? $this->agent, 'sanctum');
        $body = $this->getJson('/api/rappels')->assertOk()->json();
        Tenant::set($this->agence->id, false);

        return $body;
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function un_depart_proche_avec_un_reste_a_payer_est_rappele(): void
    {
        $fatou = $this->client('Fatou', 'Sarr');
        $res = $this->hotel($fatou, 3, 5, 300000, 100000);
        $this->hotel($this->client('Awa', 'Ndiaye'), 3, 5, 200000, 200000);  // soldé
        $this->hotel($this->client('Moussa', 'Fall'), 12, 14, 200000);       // départ trop loin

        $body = $this->rappels();

        $this->assertCount(1, $body['rappels']['reste']);
        $x = $body['rappels']['reste'][0];
        $this->assertSame('Fatou Sarr', $x['client']);
        $this->assertEquals(200000, $x['montant']);
        $this->assertSame("/reservations/{$res->id}", $x['url']);
        $this->assertSame('Hôtel Teranga', $x['detail']);
        $this->assertSame(1, $body['urgents']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function un_passeport_trop_court_pour_le_voyage_est_rappele_sans_son_numero(): void
    {
        // Valable 2 mois après le retour : trop court ; numéro jamais renvoyé
        $court = $this->client('Aminata', 'Diop', ['passeport_numero' => 'A99887766', 'passeport_expiration' => now()->addDays(25)->addMonths(2)->toDateString()]);
        $this->hotel($court, 20, 25);
        // Valable 3 ans : rien à dire
        $this->hotel($this->client('Ousmane', 'Ba', ['passeport_expiration' => now()->addYears(3)->toDateString()]), 20, 25);
        // Expiré avant même le départ
        $expire = $this->client('Khady', 'Faye', ['passeport_expiration' => now()->addDays(10)->toDateString()]);
        $this->hotel($expire, 20, 25);
        // Demande de visa : le passeport du demandeur compte
        $visa = DemandeVisa::create(['agency_id' => $this->agence->id, 'client_id' => $this->client('Ibrahima', 'Sow')->id, 'reference' => 'VIS-' . Str::random(5),
            'pays_destination' => 'France', 'statut' => DemandeVisa::STATUT_DECIDE, 'montant_total' => 0, 'date_voyage' => now()->addDays(30)->toDateString()]);
        $visa->demandeurs()->create(['agency_id' => $this->agence->id, 'position' => 1, 'nom' => 'Sow', 'prenom' => 'Ibrahima',
            'passeport_expiration' => now()->addDays(40)->toDateString()]);

        Tenant::reset();
        $this->actingAs($this->agent, 'sanctum');
        $reponse = $this->getJson('/api/rappels')->assertOk();
        $this->assertStringNotContainsString('A99887766', $reponse->getContent());
        $p = collect($reponse->json('rappels.passeports'))->keyBy('personne');

        $this->assertCount(3, $p);
        $this->assertFalse($p['Aminata Diop']['expire_avant_depart']);
        $this->assertSame('retour', $p['Aminata Diop']['apres']);
        $this->assertTrue($p['Khady Faye']['expire_avant_depart']);
        $this->assertSame("/visas/{$visa->id}", $p['Ibrahima Sow']['url']);
        $this->assertArrayNotHasKey('Ousmane Ba', $p->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function un_devis_et_un_visa_en_attente_avant_un_depart_proche_sont_rappeles(): void
    {
        $devis = $this->hotel($this->client('Mariama', 'Kane'), 10, 12, 150000, 0, Reservation::STATUT_EN_ATTENTE);
        $this->hotel($this->client('Lamine', 'Gueye'), 30, 32, 150000, 0, Reservation::STATUT_EN_ATTENTE);  // trop loin
        $mk = fn (string $statut, int $dans) => DemandeVisa::create(['agency_id' => $this->agence->id, 'client_id' => $this->client('Visa', Str::random(5))->id,
            'reference' => 'VIS-' . Str::random(5), 'pays_destination' => 'Canada', 'statut' => $statut, 'montant_total' => 0,
            'date_voyage' => now()->addDays($dans)->toDateString()]);
        $depose = $mk(DemandeVisa::STATUT_DEPOSE, 5);
        $mk(DemandeVisa::STATUT_DECIDE, 5);          // déjà décidé
        $mk(DemandeVisa::STATUT_CONSTITUTION, 40);   // départ lointain

        $body = $this->rappels();

        $this->assertSame([$devis->id], array_column($body['rappels']['devis'], 'id'));
        $this->assertSame([$depose->id], array_column($body['rappels']['visas'], 'id'));
        $this->assertSame('Déposé, en attente', $body['rappels']['visas'][0]['etape']);
        $this->assertSame([], $body['rappels']['reste'], 'un devis en brouillon n\'est pas dû');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function les_clients_partis_l_an_dernier_a_cette_periode_sont_a_relancer(): void
    {
        $ilYaUnAn = now()->subYearNoOverflow();
        $omar = $this->client('Omar', 'Diallo');
        $this->vol($omar, $ilYaUnAn->copy()->addDays(10));
        // Déjà revenue : une vente récente
        $binta = $this->client('Binta', 'Camara');
        $this->vol($binta, $ilYaUnAn->copy()->addDays(12));
        $this->vol($binta, now()->addDays(60), Reservation::STATUT_CONFIRME, now()->subDays(10));
        // Hors de la période
        $this->vol($this->client('Cheikh', 'Mbaye'), $ilYaUnAn->copy()->subDays(5));
        $this->vol($this->client('Rokhaya', 'Sy'), $ilYaUnAn->copy()->addDays(45));

        $body = $this->rappels();

        $this->assertSame([$omar->id], array_column($body['rappels']['relancer'], 'client_id'));
        $this->assertSame("/clients/{$omar->id}", $body['rappels']['relancer'][0]['client_url']);
        $this->assertSame(['de' => 'Dakar', 'vers' => 'Djeddah'], $body['rappels']['relancer'][0]['trajet']);
        $this->assertSame(0, $body['urgents'], 'les relances ne sont pas urgentes');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function une_autre_agence_ne_voit_pas_ces_rappels(): void
    {
        $this->hotel($this->client('Fatou', 'Sarr'), 3, 5, 300000);
        Tenant::reset();
        [, $autre] = $this->agence();

        $this->actingAs($autre, 'sanctum');
        $body = $this->getJson('/api/rappels')->assertOk()->json();

        $this->assertSame([], $body['rappels']['reste']);
        $this->assertSame(0, $body['urgents']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function la_notification_ne_repart_que_s_il_y_a_du_nouveau(): void
    {
        Mail::fake();
        $fatou = $this->client('Fatou', 'Sarr');
        $res = $this->hotel($fatou, 3, 5, 300000);
        Tenant::reset();
        $lancer = fn () => $this->assertSame(0, Artisan::call('notifications:rappels', ['--agency' => $this->agence->id]));
        $deUser = fn (User $u) => Notification::withoutGlobalScopes()->where('user_id', $u->id)->where('type', 'rappels')->orderBy('id')->get();

        $lancer();
        $this->assertCount(1, $deUser($this->agent));
        $this->assertCount(1, $deUser($this->owner));
        // Le même résumé part par e-mail, au propriétaire comme à l'agent
        foreach ([$this->owner, $this->agent] as $membre) {
            Mail::assertSent(\App\Mail\RappelsMail::class, fn ($m) => $m->hasTo($membre->email) && $m->titre === '1 départ avec un reste à payer'
                && $m->sortes[0]['lignes'][0]['nom'] === 'Fatou Sarr' && str_contains($m->sortes[0]['lignes'][0]['quoi'], 'reste 300'));
        }
        $envoyes = Mail::sent(\App\Mail\RappelsMail::class)->count();
        $n = $deUser($this->agent)->first();
        $this->assertSame('1 départ avec un reste à payer', $n->title);
        $this->assertStringStartsWith('Fatou Sarr, ', $n->body);
        $this->assertStringEndsWith('Ouvrez la page Rappels pour vous en occuper.', $n->body);
        $this->assertSame('/rappels', $n->url);

        // Rien de nouveau : pas de seconde notification, ni de second e-mail
        $lancer();
        $this->assertCount(1, $deUser($this->agent));
        $this->assertSame($envoyes, Mail::sent(\App\Mail\RappelsMail::class)->count());

        // L'agent l'a lue ; un devis arrive : nouvelle notification, l'ancienne non lue de l'owner est remplacée
        $n->forceFill(['read_at' => now()])->save();
        Tenant::set($this->agence->id, false);
        $this->hotel($this->client('Mariama', 'Kane'), 5, 6, 100000, 0, Reservation::STATUT_EN_ATTENTE);
        Tenant::reset();
        $lancer();
        $this->assertCount(2, $deUser($this->agent));
        $this->assertCount(1, $deUser($this->owner));
        $this->assertSame('2 rappels à traiter', $deUser($this->owner)->first()->title);
        $this->assertSame('1 départ avec un reste à payer, 1 devis pas encore confirmé. Pour Fatou Sarr et Mariama Kane.', $deUser($this->owner)->first()->body);

        // Le détail se recalcule à l'ouverture
        $this->actingAs($this->owner, 'sanctum');
        $ctx = $this->getJson('/api/notifications/' . $deUser($this->owner)->first()->id)->assertOk()->json('contexte');
        $this->assertCount(2, $ctx['liste']['items']);
        $this->assertSame('/rappels', $ctx['liens'][0]['url']);

        // Tout est réglé : la notification non lue disparaît, la lue reste
        Tenant::set($this->agence->id, false);
        Reservation::query()->update(['statut' => Reservation::STATUT_ANNULE]);
        Tenant::reset();
        $this->app['auth']->forgetGuards();
        $lancer();
        $this->assertCount(0, $deUser($this->owner));
        $this->assertCount(1, $deUser($this->agent)->whereNotNull('read_at'));
        $this->assertTrue($res->fresh()->statut === Reservation::STATUT_ANNULE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function les_clients_a_relancer_partent_avec_l_option_ou_le_lundi(): void
    {
        $this->vol($this->client('Omar', 'Diallo'), now()->subYearNoOverflow()->addDays(10));
        Tenant::reset();
        $this->travelTo(now()->next(\Carbon\Carbon::TUESDAY)->setTime(8, 30));

        $this->assertSame(0, Artisan::call('notifications:rappels', ['--agency' => $this->agence->id]));
        $this->assertSame(0, Notification::withoutGlobalScopes()->where('agency_id', $this->agence->id)->where('type', 'clients_a_relancer')->count());

        $this->assertSame(0, Artisan::call('notifications:rappels', ['--agency' => $this->agence->id, '--relances' => true]));
        $n = Notification::withoutGlobalScopes()->where('user_id', $this->agent->id)->where('type', 'clients_a_relancer')->sole();
        $this->assertSame("1 client de l'an dernier à relancer", $n->title);
        $this->assertSame('/rappels#relancer', $n->url);
        $this->travelBack();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function une_agence_en_essai_est_prevenue_mais_pas_une_agence_suspendue(): void
    {
        $this->hotel($this->client('Fatou', 'Sarr'), 3, 5, 300000);
        Tenant::reset();
        $compter = fn () => Notification::withoutGlobalScopes()->where('agency_id', $this->agence->id)->where('type', 'rappels')->count();

        $this->agence->forceFill(['status' => Agency::STATUS_SUSPENDED])->save();
        Artisan::call('notifications:rappels', ['--agency' => $this->agence->id]);
        $this->assertSame(0, $compter());

        $this->agence->forceFill(['status' => Agency::STATUS_TRIAL])->save();
        Artisan::call('notifications:rappels', ['--agency' => $this->agence->id]);
        $this->assertSame(2, $compter(), 'owner et agent');

        Notification::withoutGlobalScopes()->where('agency_id', $this->agence->id)->delete();
        $this->agence->forceFill(['trial_ends_at' => now()->subDay()])->save();
        Artisan::call('notifications:rappels', ['--agency' => $this->agence->id]);
        $this->assertSame(0, $compter(), 'Essai terminé : plus de rappels.');
    }
}
