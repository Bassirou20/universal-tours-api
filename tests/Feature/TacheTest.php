<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Cotation;
use App\Models\Notification;
use App\Models\Tache;
use App\Models\User;
use App\Support\TacheReglages;
use App\Support\Tenant;
use App\Mail\TacheMail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Tâches de l'équipe : écrites à la main, créées automatiquement, rappelées le matin. */
class TacheTest extends TestCase
{
    private Agency $agence;
    private User $patron;
    private User $agent;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        [$this->agence, $this->patron, $this->agent, $this->client] = $this->agence();
        $this->actingAs($this->agent, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(): array
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $a = Agency::create(['name' => 'Tâches ' . Str::random(4), 'slug' => 'taches-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $u = fn (string $role, string $nom) => User::create(['agency_id' => $a->id, 'nom' => $nom, 'prenom' => 'Test', 'role' => $role, 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password')]);
        $patron = $u(User::ROLE_OWNER, 'Patron');
        $agent = $u(User::ROLE_AGENT, 'Agent');
        Tenant::set($a->id, false);
        $c = Client::create(['nom' => 'Sarr', 'prenom' => 'Fatou', 'telephone' => '770000001']);
        Tenant::reset();

        return [$a, $patron, $agent, $c];
    }

    private function cotation(array $o = []): int
    {
        return $this->postJson('/api/cotations', $o + ['titre' => 'Circuit Saloum', 'client_id' => $this->client->id, 'pax_payants' => 2,
            'lignes' => [['prestation' => 'Bus', 'type' => 'fixe', 'cout_unitaire' => 100000]]])->assertCreated()->json('id');
    }

    /** Tâches automatiques de l'agence encore à faire. */
    private function autos(?string $type = null)
    {
        return Tache::withoutGlobalScopes()->whereNull('deleted_at')->whereNull('fait_le')->where('agency_id', $this->agence->id)->whereNotNull('auto_type')
            ->when($type, fn ($q) => $q->where('auto_type', $type))->orderBy('id')->get();
    }

    private function regler(array $r): void
    {
        $this->actingAs($this->patron, 'sanctum')->patchJson('/api/agency/me', ['tache_reglages' => $r])->assertOk();
        $this->actingAs($this->agent, 'sanctum');
    }

    #[Test]
    public function a_member_writes_gives_and_ticks_tasks(): void
    {
        Mail::fake();
        $this->postJson('/api/taches', ['titre' => ''])->assertStatus(422);
        $c = $this->cotation();
        $mienne = $this->postJson('/api/taches', ['titre' => 'Confirmer l\'option', 'echeance' => now()->subDay()->toDateString(), 'sujet_type' => 'cotation', 'sujet_id' => $c])
            ->assertCreated()->assertJsonPath('client.nom', 'Sarr')->assertJsonPath('sujet.url', "/devis/{$c}")->json('id');
        $this->assertSame(0, Notification::where('type', 'tache_assignee')->where('agency_id', $this->agence->id)->count());
        $patron = $this->postJson('/api/taches', ['titre' => 'Signer le contrat', 'echeance' => now()->toDateString(), 'assigne_a' => $this->patron->id])->assertCreated()->json('id');
        $this->assertSame(1, Notification::where('type', 'tache_assignee')->where('user_id', $this->patron->id)->count());
        $this->postJson('/api/taches', ['titre' => 'Un jour', 'assigne_a' => $this->agent->id])->assertCreated();
        // La tâche confiée part aussi par e-mail ; celle qu'on se donne, non
        Mail::assertSent(TacheMail::class, fn (TacheMail $m) => $m->hasTo($this->patron->email) && $m->cas === TacheMail::CONFIEE
            && $m->taches[0]['titre'] === 'Signer le contrat' && $m->auteur === 'Test Agent');
        Mail::assertSent(TacheMail::class, 1);
        $this->assertStringContainsString('Signer le contrat', (new TacheMail($this->patron, TacheMail::CONFIEE, [TacheMail::ligne(Tache::find($patron))], 'Test Agent'))->render());

        // « moi » : les miennes et celles de toute l'équipe
        $this->getJson('/api/taches?qui=moi')->assertOk()->assertJsonPath('compteurs.retard', 1)->assertJsonPath('compteurs.aujourdhui', 0)
            ->assertJsonPath('compteurs.sans_date', 1)->assertJsonPath('compteurs.total', 2)->assertJsonPath('data.0.id', $mienne);
        $this->getJson('/api/taches')->assertOk()->assertJsonPath('compteurs.total', 3)->assertJsonPath('data.1.id', $patron)->assertJsonPath('data.2.titre', 'Un jour');
        $this->getJson("/api/taches?qui={$this->patron->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/taches?sujet_type=cotation&sujet_id={$c}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/taches?search=fatou')->assertOk()->assertJsonCount(1, 'data');

        $this->postJson("/api/taches/{$mienne}/faite", ['faite' => true])->assertOk()->assertJsonPath('fait_par.nom', 'Agent');
        $this->getJson('/api/taches?vue=faites')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $mienne);
        $this->postJson("/api/taches/{$mienne}/faite", ['faite' => false])->assertOk()->assertJsonPath('fait_le', null);
        $this->putJson("/api/taches/{$mienne}", ['titre' => 'Confirmer demain', 'echeance' => null])->assertOk()->assertJsonPath('echeance', null);
        $this->deleteJson("/api/taches/{$mienne}")->assertOk();
        $this->getJson('/api/taches')->assertJsonPath('compteurs.total', 2);
    }

    #[Test]
    public function a_sent_quote_gives_one_follow_up_task(): void
    {
        $c = $this->cotation();
        $this->assertCount(0, $this->autos()); // « terminer la proposition » est éteinte au départ
        $this->putJson("/api/cotations/{$c}", ['statut' => 'envoyee'])->assertOk();
        $t = $this->autos('relance_cotation')->sole();
        $this->assertStringContainsString('Fatou Sarr', $t->titre);
        $this->assertStringContainsString('Circuit Saloum', $t->titre);
        $this->assertSame(now()->addDays(3)->toDateString(), $t->echeance->toDateString());

        // L'échéance changée à la main reste, même si la cotation est modifiée
        $this->putJson("/api/taches/{$t->id}", ['echeance' => now()->addDays(9)->toDateString()])->assertOk();
        $this->putJson("/api/cotations/{$c}", ['titre' => 'Circuit Casamance'])->assertOk();
        $t->refresh();
        $this->assertStringContainsString('Circuit Casamance', $t->titre);
        $this->assertSame(now()->addDays(9)->toDateString(), $t->echeance->toDateString());

        // Page Rappels : pas deux fois la même relance
        Cotation::withoutGlobalScopes()->whereKey($c)->update(['envoyee_le' => now()->subDays(5)]);
        $this->getJson('/api/rappels')->assertOk()->assertJsonCount(0, 'rappels.cotations');

        // Supprimée par l'équipe : elle ne revient pas quand la cotation est modifiée…
        $this->deleteJson("/api/taches/{$t->id}")->assertOk();
        $this->putJson("/api/cotations/{$c}", ['titre' => 'Circuit Saloum 2'])->assertOk();
        $this->assertCount(0, $this->autos());
        $this->getJson('/api/rappels')->assertJsonCount(1, 'rappels.cotations');
        // … mais une proposition renvoyée se relance à nouveau
        $this->putJson("/api/cotations/{$c}", ['statut' => 'brouillon'])->assertOk();
        $this->travel(1)->minutes();
        $this->putJson("/api/cotations/{$c}", ['statut' => 'envoyee'])->assertOk();
        $this->assertCount(1, $this->autos('relance_cotation'));
        $this->putJson("/api/cotations/{$c}", ['statut' => 'refusee'])->assertOk();
        $this->assertCount(0, $this->autos());
    }

    #[Test]
    public function the_agency_chooses_its_automatic_tasks(): void
    {
        $this->getJson('/api/agency/me')->assertOk()->assertJsonPath('tache_reglages.carnet_voyage.jours', 7);
        $this->regler(['relance_cotation' => ['actif' => false, 'jours' => 3], 'cotation_a_envoyer' => ['actif' => true, 'jours' => 1]]);
        $this->assertSame(['actif' => true, 'jours' => 7], TacheReglages::pour($this->agence->fresh())['carnet_voyage']); // ce qui n'est pas envoyé reste

        $c = $this->cotation();
        $t = $this->autos()->sole();
        $this->assertSame('cotation_a_envoyer', $t->auto_type);
        $this->assertSame(now()->addDay()->toDateString(), $t->echeance->toDateString());
        $this->putJson("/api/cotations/{$c}", ['statut' => 'envoyee'])->assertOk();
        $this->assertNotNull($t->fresh()->fait_le); // envoyée : le travail est fait
        $this->assertCount(0, $this->autos('relance_cotation'));
        $this->patchJson('/api/agency/me', ['tache_reglages' => ['relance_cotation' => ['actif' => true, 'jours' => 5]]])->assertStatus(403); // un agent ne règle pas
        $this->actingAs($this->patron, 'sanctum')->patchJson('/api/agency/me', ['tache_reglages' => ['relance_cotation' => ['actif' => true, 'jours' => 99]]])->assertStatus(422);
    }

    #[Test]
    public function a_departure_gives_its_travel_documents_task(): void
    {
        $this->regler(['retour_voyage' => ['actif' => true, 'jours' => 2]]);
        $v = $this->postJson('/api/voyages', ['nom' => 'Saint-Louis', 'categorie' => 'Circuit', 'tarifs' => [['libelle' => 'Adulte', 'prix' => 50000, 'personnes' => 1]]])->assertCreated()->json();
        $d = $this->postJson("/api/voyages/{$v['id']}/departs", ['date_depart' => now()->addDays(30)->toDateString(), 'date_retour' => now()->addDays(33)->toDateString(), 'places' => 20])->assertCreated()->json('id');
        $tarif = $v['tarifs'][0]['id'];
        $inscrire = fn (Client $c) => $this->postJson('/api/inscriptions', ['depart_id' => $d, 'client_id' => $c->id, 'lignes' => [['tarif_id' => $tarif, 'quantite' => 1]]])->assertCreated()->json('id');
        $this->assertCount(0, $this->autos());

        $i = $inscrire($this->client);
        $t = $this->autos('carnet_voyage')->sole();
        $this->assertStringContainsString('Saint-Louis', $t->titre);
        $this->assertSame(now()->addDays(23)->toDateString(), $t->echeance->toDateString());
        $this->assertSame(now()->addDays(35)->toDateString(), $this->autos('retour_voyage')->sole()->echeance->toDateString());
        $this->getJson('/api/taches')->assertOk()->assertJsonPath('data.0.sujet.url', "/departs/{$d}");

        Tenant::set($this->agence->id, false);
        $awa = Client::create(['nom' => 'Diop', 'prenom' => 'Awa']);
        Tenant::reset();
        $j = $inscrire($awa);
        $this->assertSame($t->id, $this->autos('carnet_voyage')->sole()->id); // une tâche par départ, pas par client

        // Départ déplacé : l'échéance suit
        $this->putJson("/api/departs/{$d}", ['date_depart' => now()->addDays(40)->toDateString(), 'date_retour' => now()->addDays(43)->toDateString()])->assertOk();
        $this->assertSame(now()->addDays(33)->toDateString(), $t->fresh()->echeance->toDateString());

        // Plus aucun inscrit : plus rien à envoyer
        foreach ([$i, $j] as $x) {
            $this->postJson("/api/inscriptions/{$x}/annuler", ['motif' => 'Empêchement'])->assertOk();
        }
        $this->assertCount(0, $this->autos());
    }

    #[Test]
    public function each_member_is_told_once_in_the_morning(): void
    {
        Mail::fake();
        $creer = fn (string $titre, ?User $u, int $jours) => $this->postJson('/api/taches', ['titre' => $titre, 'assigne_a' => $u?->id, 'echeance' => now()->addDays($jours)->toDateString()])->assertCreated()->json('id');
        $creer('Appeler Awa', $this->agent, 0);
        $equipe = $creer('Payer l\'hôtel', null, -1);
        $creer('Plus tard', $this->agent, 4);
        $lancer = function () {
            Tenant::reset();
            $this->artisan('notifications:rappels', ['--agency' => $this->agence->slug])->assertSuccessful();

            return Notification::where('agency_id', $this->agence->id)->where('type', 'taches_du_jour');
        };

        $agent = $lancer()->where('user_id', $this->agent->id)->sole();
        $this->assertSame("2 tâches à faire aujourd'hui", $agent->title);
        $this->assertSame("Payer l'hôtel, Appeler Awa. 1 en retard.", $agent->body);
        $this->assertSame("1 tâche à faire aujourd'hui", $lancer()->where('user_id', $this->patron->id)->sole()->title);
        $this->assertSame(2, $lancer()->count()); // rien de nouveau : rien de plus

        // Le même rappel par e-mail, une fois
        $mails = fn () => Mail::sent(TacheMail::class, fn (TacheMail $m) => $m->cas === TacheMail::DU_JOUR);
        $this->assertCount(2, $mails());
        $pourAgent = $mails()->first(fn (TacheMail $m) => $m->hasTo($this->agent->email));
        $this->assertSame(['Payer l\'hôtel', 'Appeler Awa'], array_column($pourAgent->taches, 'titre'));
        $this->assertTrue($pourAgent->taches[0]['retard']);
        $this->assertSame("2 tâches à faire aujourd'hui, dont 1 en retard", $pourAgent->envelope()->subject);
        $this->assertStringContainsString('En retard', $pourAgent->render());

        $this->actingAs($this->agent, 'sanctum')->postJson("/api/taches/{$equipe}/faite", ['faite' => true])->assertOk();
        $this->assertSame(0, $lancer()->where('user_id', $this->patron->id)->count()); // plus rien à faire : retirée
    }

    #[Test]
    public function another_agency_sees_and_touches_nothing(): void
    {
        $c = $this->cotation();
        $id = $this->postJson('/api/taches', ['titre' => 'Privée', 'sujet_type' => 'cotation', 'sujet_id' => $c])->assertCreated()->json('id');
        [, , $autre, $client] = $this->agence();
        Tenant::reset();
        $this->actingAs($autre, 'sanctum');
        $this->getJson('/api/taches')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson("/api/taches/{$id}", ['titre' => 'Vue'])->assertNotFound();
        $this->postJson("/api/taches/{$id}/faite", ['faite' => true])->assertNotFound();
        $this->deleteJson("/api/taches/{$id}")->assertNotFound();
        $this->postJson('/api/taches', ['titre' => 'X', 'sujet_type' => 'cotation', 'sujet_id' => $c])->assertStatus(422);
        $this->postJson('/api/taches', ['titre' => 'X', 'assigne_a' => $this->agent->id])->assertStatus(422);
        $this->postJson('/api/taches', ['titre' => 'X', 'client_id' => $this->client->id])->assertStatus(422);
        $this->postJson('/api/taches', ['titre' => 'X', 'client_id' => $client->id])->assertCreated();
    }

    #[Test]
    public function a_task_can_have_a_precise_day_and_time(): void
    {
        $demain = today()->addDay()->toDateString();
        $id = $this->postJson('/api/taches', ['titre' => 'Appeler Mme Sarr', 'echeance' => $demain, 'heure' => '10:30'])
            ->assertCreated()->assertJsonPath('heure', '10:30')->json('id');
        $this->assertSame('10:30', $this->getJson('/api/taches')->assertOk()->collect('data')->firstWhere('id', $id)['heure']);

        // Une heure sans jour, ou mal écrite : refusée ; sans jour, l'heure s'efface
        $this->postJson('/api/taches', ['titre' => 'X', 'heure' => '10:30'])->assertStatus(422)->assertJsonValidationErrors('heure');
        $this->postJson('/api/taches', ['titre' => 'X', 'echeance' => $demain, 'heure' => '25h'])->assertStatus(422)->assertJsonValidationErrors('heure');
        $this->putJson("/api/taches/{$id}", ['echeance' => null])->assertOk()->assertJsonPath('heure', null);

        // Le même jour, la plus tôt d'abord, celle sans heure à la fin
        $this->postJson('/api/taches', ['titre' => 'Sans heure', 'echeance' => $demain])->assertCreated();
        $this->postJson('/api/taches', ['titre' => 'À 15 h', 'echeance' => $demain, 'heure' => '15:00'])->assertCreated();
        $this->postJson('/api/taches', ['titre' => 'À 9 h', 'echeance' => $demain, 'heure' => '09:00'])->assertCreated();
        $titres = $this->getJson('/api/taches')->collect('data')->where('echeance', $demain)->pluck('titre')->values()->all();
        $this->assertSame(['À 9 h', 'À 15 h', 'Sans heure'], $titres);
    }

    #[Test]
    public function an_email_reminds_the_task_thirty_minutes_before_its_time(): void
    {
        Mail::fake();
        $this->travelTo(today()->setTime(9, 0));
        $pour = fn (string $heure, array $o = []) => $this->postJson('/api/taches', $o + ['titre' => "Rendez-vous {$heure}", 'echeance' => today()->toDateString(), 'heure' => $heure])
            ->assertCreated()->json('id');
        $mienne = $pour('09:20', ['assigne_a' => $this->agent->id]);
        $equipe = $pour('09:25');
        $plusTard = $pour('11:00', ['assigne_a' => $this->agent->id]);
        Mail::fake(); // oublie l'e-mail « tâche confiée »

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('taches:heure', ['--agency' => $this->agence->id]));
        Mail::assertSent(TacheMail::class, fn ($m) => $m->hasTo($this->agent->email) && $m->cas === TacheMail::HEURE && $m->taches[0]['heure'] === '9 h 20');
        // Celle de toute l'équipe : au patron aussi ; celle de 11 h : pas encore
        Mail::assertSent(TacheMail::class, fn ($m) => $m->hasTo($this->patron->email) && $m->taches[0]['titre'] === 'Rendez-vous 09:25');
        Mail::assertNotSent(TacheMail::class, fn ($m) => $m->taches[0]['titre'] === 'Rendez-vous 11:00');
        $this->assertTrue(Notification::withoutGlobalScopes()->where('user_id', $this->agent->id)->where('type', 'tache_heure')->where('title', 'À 9 h 20 : Rendez-vous 09:20')->exists());

        // Une seule fois
        $avant = Mail::sent(TacheMail::class)->count();
        \Illuminate\Support\Facades\Artisan::call('taches:heure', ['--agency' => $this->agence->id]);
        $this->assertSame($avant, Mail::sent(TacheMail::class)->count());

        // Changer l'heure remet le rappel en route ; une tâche faite n'est pas rappelée
        $this->putJson("/api/taches/{$mienne}", ['heure' => '09:40'])->assertOk();
        $this->postJson("/api/taches/{$plusTard}/faite", ['faite' => true])->assertOk();
        $this->travelTo(today()->setTime(10, 45));
        \Illuminate\Support\Facades\Artisan::call('taches:heure', ['--agency' => $this->agence->id]);
        $this->assertSame($avant + 1, Mail::sent(TacheMail::class)->count());
        Mail::assertSent(TacheMail::class, fn ($m) => $m->taches[0]['heure'] === '9 h 40');

        // Écrire une tâche pour une heure déjà passée ne déclenche pas de rappel
        $pour('08:00');
        \Illuminate\Support\Facades\Artisan::call('taches:heure', ['--agency' => $this->agence->id]);
        $this->assertSame($avant + 1, Mail::sent(TacheMail::class)->count());
        $this->assertNotNull(Tache::withoutGlobalScopes()->find($equipe)->rappel_heure_le);
    }
}
