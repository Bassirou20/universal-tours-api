<?php

namespace Tests\Feature;

use App\Mail\MessageClientMail;
use App\Mail\RappelsMail;
use App\Mail\TacheMail;
use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\Notification;
use App\Models\Reservation;
use App\Models\Tache;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Les rappels arrivent à ceux qu'ils concernent : les personnes d'une tâche et celui qui l'a
 * confiée, le membre qui suit une vente et les responsables ; et le message au client part
 * au nom de l'agent qui suit son dossier.
 */
class RappelsConcernesTest extends TestCase
{
    private Agency $agence;
    private User $patron;
    private User $awa;
    private User $modou;
    private User $comptable;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Mail::fake();
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $this->agence = Agency::create(['name' => 'Concernés ' . Str::random(4), 'slug' => 'concernes-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(), 'email_contact' => 'contact@concernes.test']);
        $this->patron = $this->membre(User::ROLE_OWNER, 'Khady', 'Patron');
        $this->awa = $this->membre(User::ROLE_AGENT, 'Awa', 'Diop');
        $this->modou = $this->membre(User::ROLE_AGENT, 'Modou', 'Fall');
        $this->comptable = $this->membre(User::ROLE_COMPTABLE, 'Rama', 'Compte');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function membre(string $role, string $prenom, string $nom, ?Agency $a = null): User
    {
        return User::create(['agency_id' => ($a ?? $this->agence)->id, 'prenom' => $prenom, 'nom' => $nom, 'role' => $role, 'actif' => true,
            'email' => Str::lower($prenom . '-' . Str::random(10)) . '@test.local', 'password' => Hash::make('password'), 'email_verified_at' => now()]);
    }

    /** Vente de l'hôtel par ce membre (ou importée, sans auteur), facturée il y a $jours jours. */
    private function vente(?User $par, string $client, float $montant, int $jours = 20): array
    {
        Tenant::set($this->agence->id, false);
        $c = Client::create(['prenom' => $client, 'nom' => 'Ba', 'telephone' => '770000001', 'email' => Str::lower($client) . '@client.test']);
        $r = new Reservation(['client_id' => $c->id, 'type' => Reservation::TYPE_HOTEL, 'reference' => 'CON-' . Str::random(6), 'statut' => Reservation::STATUT_CONFIRME, 'montant_total' => $montant]);
        $r->forceFill(['created_by' => $par?->id])->save();
        $f = Facture::create(['reservation_id' => $r->id, 'numero' => 'F-' . Str::random(6), 'date_facture' => now()->subDays($jours)->toDateString(),
            'montant_sous_total' => $montant, 'montant_taxes' => 0, 'montant_total' => $montant, 'statut' => 'emis']);
        Tenant::reset();

        return [$c, $r, $f];
    }

    private function mailsA(User $u, string $classe = RappelsMail::class)
    {
        return Mail::sent($classe, fn ($m) => $m->hasTo($u->email))->values();
    }

    #[Test]
    public function une_tache_se_confie_a_plusieurs_personnes(): void
    {
        $this->actingAs($this->patron, 'sanctum');
        $id = $this->postJson('/api/taches', ['titre' => 'Préparer le groupe', 'echeance' => today()->toDateString(), 'assignes' => [$this->awa->id, $this->modou->id]])
            ->assertCreated()->assertJsonPath('assignes.0.prenom', 'Awa')->assertJsonPath('assignes.1.prenom', 'Modou')->assertJsonPath('assigne.prenom', 'Awa')->json('id');
        foreach ([$this->awa, $this->modou] as $u) {
            $this->assertSame(1, Notification::withoutGlobalScopes()->where('user_id', $u->id)->where('type', 'tache_assignee')->count());
            $this->assertCount(1, $this->mailsA($u, TacheMail::class));
        }
        $this->assertStringContainsString('avec Modou Fall', html_entity_decode($this->mailsA($this->awa, TacheMail::class)[0]->render(), ENT_QUOTES));
        $this->assertCount(0, $this->mailsA($this->patron, TacheMail::class));

        // Chacun la voit dans « Pour moi » ; les autres non
        foreach ([[$this->awa, 1], [$this->modou, 1], [$this->comptable, 0], [$this->patron, 0]] as [$u, $n]) {
            $this->actingAs($u, 'sanctum')->getJson('/api/taches?qui=moi')->assertOk()->assertJsonCount($n, 'data');
            $this->getJson("/api/taches?qui={$u->id}")->assertOk()->assertJsonCount($n, 'data');
        }

        // Ajouter une personne ne prévient qu'elle ; en retirer une ne prévient personne
        $this->actingAs($this->patron, 'sanctum');
        $this->putJson("/api/taches/{$id}", ['assignes' => [$this->awa->id, $this->modou->id, $this->comptable->id]])->assertOk()->assertJsonCount(3, 'assignes');
        $this->assertCount(1, $this->mailsA($this->awa, TacheMail::class));
        $this->assertCount(1, $this->mailsA($this->comptable, TacheMail::class));
        $this->putJson("/api/taches/{$id}", ['assignes' => [$this->modou->id]])->assertOk()->assertJsonCount(1, 'assignes')->assertJsonPath('assigne.prenom', 'Modou');
        $this->assertCount(1, $this->mailsA($this->modou, TacheMail::class));

        // Changer le titre ne touche pas aux personnes ; liste vide : toute l'équipe
        $this->putJson("/api/taches/{$id}", ['titre' => 'Préparer le groupe de mars'])->assertOk()->assertJsonCount(1, 'assignes');
        $this->putJson("/api/taches/{$id}", ['assignes' => []])->assertOk()->assertJsonCount(0, 'assignes')->assertJsonPath('assigne', null);
        $this->actingAs($this->comptable, 'sanctum')->getJson('/api/taches?qui=moi')->assertJsonCount(1, 'data');

        // Personne d'une autre agence
        $autre = Agency::create(['name' => 'Autre', 'slug' => 'autre-' . Str::lower(Str::random(8)), 'ref_prefix' => 'Z' . strtoupper(Str::random(2)),
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $etranger = $this->membre(User::ROLE_AGENT, 'Loin', 'Ailleurs', $autre);
        $this->actingAs($this->patron, 'sanctum')->putJson("/api/taches/{$id}", ['assignes' => [$this->awa->id, $etranger->id]])->assertStatus(422);
        $this->postJson('/api/taches', ['titre' => 'X', 'assignes' => [$etranger->id]])->assertStatus(422);
    }

    #[Test]
    public function l_ecran_d_avant_garde_les_autres_personnes(): void
    {
        $this->actingAs($this->patron, 'sanctum');
        $id = $this->postJson('/api/taches', ['titre' => 'À deux', 'assignes' => [$this->awa->id, $this->modou->id]])->assertCreated()->json('id');
        // Il ne connaît que la première personne : la renvoyer telle quelle ne retire pas la seconde
        $this->putJson("/api/taches/{$id}", ['titre' => 'À deux, corrigée', 'assigne_a' => $this->awa->id])->assertOk()->assertJsonCount(2, 'assignes');
        $this->putJson("/api/taches/{$id}", ['assigne_a' => $this->comptable->id])->assertOk()->assertJsonCount(1, 'assignes')->assertJsonPath('assignes.0.prenom', 'Rama');
        $this->putJson("/api/taches/{$id}", ['assigne_a' => null])->assertOk()->assertJsonCount(0, 'assignes');
    }

    #[Test]
    public function celui_qui_a_confie_la_tache_est_rappele_aussi(): void
    {
        $this->travelTo(today()->setTime(9, 0));
        $this->actingAs($this->patron, 'sanctum');
        $this->postJson('/api/taches', ['titre' => 'Appeler l\'hôtel', 'echeance' => today()->toDateString(), 'heure' => '09:20', 'assignes' => [$this->awa->id, $this->modou->id]])->assertCreated();
        Mail::fake();

        Artisan::call('taches:heure', ['--agency' => $this->agence->id]);
        $this->assertCount(3, Mail::sent(TacheMail::class));
        $texte = html_entity_decode($this->mailsA($this->patron, TacheMail::class)->sole()->render(), ENT_QUOTES);
        $this->assertStringContainsString('la tâche que vous avez confiée à Awa Diop et Modou Fall', $texte);
        $this->assertStringNotContainsString('cochez', $texte);
        $this->assertStringContainsString('elle sera faite aussi pour Modou Fall', html_entity_decode($this->mailsA($this->awa, TacheMail::class)->sole()->render(), ENT_QUOTES));
        $this->assertStringStartsWith('Confiée à Awa Diop et Modou Fall.', Notification::withoutGlobalScopes()->where('user_id', $this->patron->id)->where('type', 'tache_heure')->sole()->body);
        $this->assertCount(0, $this->mailsA($this->comptable, TacheMail::class));
    }

    #[Test]
    public function le_matin_les_taches_confiees_sont_dites_a_part(): void
    {
        $this->actingAs($this->patron, 'sanctum');
        $this->postJson('/api/taches', ['titre' => 'Payer | le bus', 'echeance' => today()->subDay()->toDateString(), 'assignes' => [$this->awa->id]])->assertCreated();
        Mail::fake();
        $lancer = function () {
            Tenant::reset();
            Artisan::call('notifications:rappels', ['--agency' => $this->agence->id]);
        };
        $lancer();
        $m = $this->mailsA($this->patron, TacheMail::class)->sole();
        $this->assertSame("1 tâche que vous avez confiée est à faire aujourd'hui, en retard", $m->envelope()->subject);
        $html = html_entity_decode($m->render(), ENT_QUOTES);
        $this->assertStringContainsString('Awa Diop', $html);
        $this->assertStringContainsString('Payer / le bus', $html);
        $this->assertStringNotContainsString('Voici ce qui vous attend', $html);
        $n = Notification::withoutGlobalScopes()->where('user_id', $this->patron->id)->where('type', 'taches_du_jour')->sole();
        $this->assertSame('Payer | le bus (Awa Diop). 1 en retard.', $n->body);
        $this->assertSame('1 tâche à faire aujourd\'hui, en retard', $this->mailsA($this->awa, TacheMail::class)->sole()->envelope()->subject);
        $this->assertCount(0, $this->mailsA($this->modou, TacheMail::class));

        // Une tâche à lui en plus : les deux sont annoncées ; rien de nouveau ensuite : rien
        $this->actingAs($this->patron, 'sanctum')->postJson('/api/taches', ['titre' => 'Signer', 'echeance' => today()->toDateString(), 'assignes' => [$this->patron->id]])->assertCreated();
        $lancer();
        $deux = $this->mailsA($this->patron, TacheMail::class);
        $this->assertCount(2, $deux);
        $this->assertSame("1 tâche à faire aujourd'hui et 1 confiée à vos collègues, dont 1 en retard", $deux[1]->envelope()->subject);
        $this->assertStringContainsString('Vous avez aussi confié cette tâche', html_entity_decode($deux[1]->render(), ENT_QUOTES));
        $lancer();
        $this->assertCount(2, $this->mailsA($this->patron, TacheMail::class));
    }

    #[Test]
    public function les_factures_a_relancer_partent_par_email_a_ceux_qui_les_suivent(): void
    {
        [, , $deAwa] = $this->vente($this->awa, 'Fatou', 300000);
        $this->vente(null, 'Importée', 100000);
        $scan = fn () => Artisan::call('notifications:scan-overdue', ['--agency' => $this->agence->id]);
        $scan();

        // Responsable et comptable : tout ; l'agente : ses ventes ; l'autre agent : rien
        foreach ([$this->patron, $this->comptable] as $u) {
            $this->assertSame('2 factures à relancer, 400 000 XOF', $this->mailsA($u)->sole()->envelope()->subject);
        }
        $m = $this->mailsA($this->awa)->sole();
        $this->assertSame('1 facture à relancer, 300 000 XOF', $m->envelope()->subject);
        $html = html_entity_decode($m->render(), ENT_QUOTES);
        $this->assertStringContainsString("facture {$deAwa->numero} du " . now()->subDays(20)->format('d/m/Y') . ', reste 300 000 XOF', $html);
        $this->assertStringContainsString("Cette facture n'est pas encore soldée chez {$this->agence->name}, plus de 7 jours après sa date.", $html);
        $this->assertStringContainsString('/factures?follow=1', $html);
        $this->assertStringNotContainsString('Importée', $html);
        $this->assertCount(0, $this->mailsA($this->modou));

        // Le lendemain, rien de nouveau : pas d'e-mail, même si la notification a été renouvelée
        $this->travel(1)->days();
        $scan();
        $this->assertCount(1, $this->mailsA($this->patron));

        // Une nouvelle facture de Modou : lui et les responsables, pas Awa
        $this->vente($this->modou, 'Ousmane', 50000, 7);
        $scan();
        $this->assertCount(1, $this->mailsA($this->awa));
        $this->assertCount(1, $this->mailsA($this->modou));
        $html = html_entity_decode($this->mailsA($this->patron)[1]->render(), ENT_QUOTES);
        $this->assertStringContainsString('1 nouvelle facture à relancer', $html);
        $this->assertStringContainsString('2 factures toujours en attente', $html);

        // Un membre parti ne reçoit plus rien
        $this->modou->forceFill(['actif' => false])->save();
        $this->vente($this->modou, 'Binta', 60000, 7);
        $scan();
        $this->assertCount(1, $this->mailsA($this->modou));
        $this->assertCount(3, $this->mailsA($this->patron));
    }

    #[Test]
    public function les_clients_de_l_an_dernier_partent_par_email_a_ceux_qui_les_suivent(): void
    {
        [, $r] = $this->vente($this->awa, 'Omar', 0);
        Tenant::set($this->agence->id, false);
        $r->hotelDetails()->create(['agency_id' => $this->agence->id, 'etablissement' => 'Hôtel Teranga',
            'date_arrivee' => now()->subYearNoOverflow()->addDays(10)->toDateString(), 'date_depart' => now()->subYearNoOverflow()->addDays(15)->toDateString()]);
        Reservation::withoutTimestamps(fn () => $r->forceFill(['created_at' => now()->subYear()])->save());
        Tenant::reset();

        for ($i = 0; $i < 2; $i++) {
            Artisan::call('notifications:rappels', ['--agency' => $this->agence->id, '--relances' => true]);
        }
        foreach ([$this->patron, $this->awa] as $u) {
            $m = $this->mailsA($u)->filter(fn ($m) => str_contains($m->envelope()->subject, "l'an dernier"))->sole();
            $this->assertSame("1 client de l'an dernier à relancer", $m->envelope()->subject);
            $this->assertStringContainsString('Omar Ba', $m->render());
        }
        $this->assertCount(0, $this->mailsA($this->modou));
        $this->assertCount(0, $this->mailsA($this->comptable));
    }

    #[Test]
    public function le_message_au_client_part_au_nom_de_l_agent_qui_suit_le_dossier(): void
    {
        [$c, $r, $f] = $this->vente($this->awa, 'Fatou', 300000);
        [, $importee] = $this->vente(null, 'Sans', 1000);
        $envoyer = function (?array $dossier) use ($c): MessageClientMail {
            Mail::fake();
            $this->postJson("/api/clients/{$c->id}/email", ['sujet' => 'Rappel', 'message' => 'Bonjour', 'dossier' => $dossier])->assertOk();

            return Mail::sent(MessageClientMail::class)->sole();
        };
        $de = config('mail.from.address');

        // Le patron écrit sur une vente d'Awa : à son nom à elle, réponses à elle et à l'agence
        $this->actingAs($this->patron, 'sanctum');
        foreach ([['type' => 'reservation', 'id' => $r->id], ['type' => 'facture', 'id' => $f->id]] as $dossier) {
            $m = $envoyer($dossier);
            $this->assertTrue($m->hasFrom($de, "Awa Diop, {$this->agence->name}"));
            $this->assertTrue($m->hasReplyTo($this->awa->email));
            $this->assertTrue($m->hasReplyTo('contact@concernes.test'));
            $this->getJson("/api/clients/{$c->id}/signataire?type={$dossier['type']}&id={$dossier['id']}")->assertOk()->assertJsonPath('membre.prenom', 'Awa')->assertJsonPath('membre.recoit', true)
                ->assertJsonMissing(['email' => $this->awa->email]);
        }

        // Sans dossier, ou dossier sans auteur : celui qui écrit
        foreach ([null, ['type' => 'reservation', 'id' => $importee->id]] as $dossier) {
            $this->assertTrue($envoyer($dossier)->hasFrom($de, "Khady Patron, {$this->agence->name}"));
        }

        // Adresse pas confirmée : les réponses n'arrivent qu'à l'agence
        $this->awa->forceFill(['email_verified_at' => null])->save();
        $m = $envoyer(['type' => 'reservation', 'id' => $r->id]);
        $this->assertTrue($m->hasFrom($de, "Awa Diop, {$this->agence->name}"));
        $this->assertFalse($m->hasReplyTo($this->awa->email));
        $this->assertTrue($m->hasReplyTo('contact@concernes.test'));

        // Awa ne travaille plus ici : celui qui écrit
        $this->awa->forceFill(['actif' => false])->save();
        $this->assertTrue($envoyer(['type' => 'reservation', 'id' => $r->id])->hasFrom($de, "Khady Patron, {$this->agence->name}"));
        $this->postJson("/api/clients/{$c->id}/email", ['sujet' => 'Rappel', 'message' => 'Bonjour', 'dossier' => ['type' => 'user', 'id' => 1]])->assertStatus(422);
    }

    #[Test]
    public function le_dossier_d_une_autre_agence_ne_donne_aucun_nom(): void
    {
        [$c] = $this->vente($this->awa, 'Fatou', 1000);
        $autre = Agency::create(['name' => 'Autre', 'slug' => 'autre-' . Str::lower(Str::random(8)), 'ref_prefix' => 'Z' . strtoupper(Str::random(2)),
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $loin = $this->membre(User::ROLE_AGENT, 'Loin', 'Ailleurs', $autre);
        Tenant::set($autre->id, false);
        $r = new Reservation(['client_id' => Client::create(['prenom' => 'X', 'nom' => 'Y', 'telephone' => '770000009'])->id, 'type' => Reservation::TYPE_HOTEL, 'reference' => 'A-' . Str::random(6), 'statut' => Reservation::STATUT_CONFIRME, 'montant_total' => 1]);
        $r->forceFill(['created_by' => $loin->id])->save();
        Tenant::reset();

        $this->actingAs($this->modou, 'sanctum')->getJson("/api/clients/{$c->id}/signataire?type=reservation&id={$r->id}")->assertOk()->assertJsonPath('membre.prenom', 'Modou');
        $this->actingAs($loin, 'sanctum')->getJson("/api/clients/{$c->id}/signataire")->assertNotFound();
    }

    #[Test]
    public function les_taches_automatiques_restent_a_celui_qui_a_fait_le_devis(): void
    {
        $this->vente($this->awa, 'Fatou', 1000);
        Tenant::set($this->agence->id, false);
        $t = new Tache;
        $t->forceFill(['agency_id' => $this->agence->id, 'titre' => 'Relancer', 'echeance' => today(), 'assigne_a' => $this->awa->id, 'auto_type' => 'relance_cotation', 'auto_cle' => 'x:' . Str::random(6)])->save();
        $this->assertSame([$this->awa->id], $t->assignes->pluck('id')->all());
        $this->assertTrue($t->estPour($this->awa->id));
        $this->assertFalse($t->estPour($this->patron->id));
        $this->assertFalse($t->confieePar($this->patron->id)); // créée toute seule : confiée par personne
    }
}
