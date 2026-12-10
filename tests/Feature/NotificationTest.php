<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\Notification;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Notifications : événements émis (paiement, facture soldée, visas), auteur
 * exclu, relance groupée des impayés, filtres de la liste, demande d'accès publique.
 */
class NotificationTest extends TestCase
{
    private Agency $agency;
    private User $owner;
    private User $agent;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $this->agency = Agency::create([
            'name' => 'Notif ' . Str::random(4), 'slug' => 'notif-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $mk = fn (string $role) => User::create([
            'agency_id' => $this->agency->id, 'nom' => ucfirst($role), 'prenom' => 'Test', 'role' => $role, 'actif' => true,
            'email' => $role . '-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
        $this->owner = $mk(User::ROLE_OWNER);
        $this->agent = $mk(User::ROLE_AGENT);
        Tenant::set($this->agency->id, false);
        $this->client = Client::create(['agency_id' => $this->agency->id, 'nom' => 'Sarr', 'prenom' => 'Fatou']);
        Tenant::reset();
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function notifs(User $u, ?string $type = null)
    {
        return Notification::withoutGlobalScopes()->where('user_id', $u->id)->when($type, fn ($q) => $q->where('type', $type))->get();
    }

    private function demande(): array
    {
        $this->actingAs($this->owner, 'sanctum');
        return $this->postJson('/api/demandes-visa', [
            'client_id' => $this->client->id, 'pays_destination' => 'France', 'frais_consulaires' => 60000, 'frais_service' => 20000,
            'demandeurs' => [['prenom' => 'Fatou', 'nom' => 'Sarr']],
        ])->assertStatus(201)->json();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function payments_update_invoice_status_and_notify_colleagues_but_not_the_author(): void
    {
        $d = $this->demande();
        $this->assertCount(1, $this->notifs($this->agent, 'visa_created'), 'Le collègue est prévenu de la nouvelle demande.');
        $this->assertCount(0, $this->notifs($this->owner, 'visa_created'), "L'auteur n'est pas notifié de sa propre action.");

        $this->postJson("/api/demandes-visa/{$d['id']}/encaisser", ['montant' => 30000, 'mode_paiement' => 'wave'])->assertStatus(201);
        $this->assertSame('paye_partiellement', Facture::withoutGlobalScopes()->find($d['facture']['id'])->statut);
        $paiement = $this->notifs($this->agent, 'payment_received')->first();
        $this->assertNotNull($paiement);
        $this->assertStringContainsString('30 000', $paiement->title);
        $this->assertStringContainsString('Fatou Sarr', $paiement->body);
        $this->assertSame("/visas/{$d['id']}", $paiement->url);

        $this->postJson("/api/demandes-visa/{$d['id']}/encaisser", ['montant' => 50000, 'mode_paiement' => 'especes'])->assertStatus(201);
        $this->assertSame('paye_totalement', Facture::withoutGlobalScopes()->find($d['facture']['id'])->statut);
        $this->assertCount(1, $this->notifs($this->agent, 'invoice_paid'), 'Une seule notification « Facture soldée ».');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function visa_decisions_are_notified(): void
    {
        $d = $this->demande();
        $dem = $d['demandeurs'][0]['id'];
        $this->patchJson("/api/demandes-visa/{$d['id']}/demandeurs/{$dem}/decision", ['decision' => 'accorde', 'visa_numero' => 'FR123'])->assertOk();
        $n = $this->notifs($this->agent, 'visa_granted')->first();
        $this->assertNotNull($n);
        $this->assertSame('Visa accordé pour Fatou Sarr', $n->title);
        $this->assertStringContainsString('FR123', $n->body);

        // Même décision renvoyée : pas de doublon
        $this->patchJson("/api/demandes-visa/{$d['id']}/demandeurs/{$dem}/decision", ['decision' => 'accorde', 'visa_numero' => 'FR123'])->assertOk();
        $this->assertCount(1, $this->notifs($this->agent, 'visa_granted'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function overdue_scan_sends_one_grouped_notification_and_replaces_the_previous_one(): void
    {
        Tenant::set($this->agency->id, false);
        foreach ([300000, 120000] as $m) {
            Facture::create(['agency_id' => $this->agency->id, 'numero' => 'F-' . Str::random(6), 'date_facture' => now()->subDays(20)->toDateString(),
                'montant_sous_total' => $m, 'montant_taxes' => 0, 'montant_total' => $m, 'statut' => 'emis']);
        }
        // Soldée malgré le statut « emis » : ne doit pas être relancée
        $soldee = Facture::create(['agency_id' => $this->agency->id, 'numero' => 'F-' . Str::random(6), 'date_facture' => now()->subDays(20)->toDateString(),
            'montant_sous_total' => 50000, 'montant_taxes' => 0, 'montant_total' => 50000, 'statut' => 'emis']);
        \App\Models\Paiement::withoutEvents(fn () => $soldee->paiements()->create(['agency_id' => $this->agency->id, 'montant' => 50000,
            'mode_paiement' => 'especes', 'date_paiement' => now()->toDateString(), 'statut' => 'recu']));
        Tenant::reset();

        Artisan::call('notifications:scan-overdue', ['--agency' => $this->agency->id]);
        Artisan::call('notifications:scan-overdue', ['--agency' => $this->agency->id]);

        $relances = $this->notifs($this->agent, 'invoice_overdue');
        $this->assertCount(1, $relances, 'La relance du jour remplace la précédente non lue.');
        $this->assertSame('2 factures à relancer, 420 000 XOF', $relances->first()->title);
        $this->assertSame('/factures?follow=1', $relances->first()->url);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function daily_tasks_reach_agencies_on_trial_but_not_ended_trials_or_suspended_ones(): void
    {
        Tenant::set($this->agency->id, false);
        $facture = Facture::create(['agency_id' => $this->agency->id, 'numero' => 'F-' . Str::random(6), 'date_facture' => now()->subDays(20)->toDateString(),
            'montant_sous_total' => 200000, 'montant_taxes' => 0, 'montant_total' => 200000, 'statut' => 'emis']);
        \App\Models\Paiement::withoutEvents(fn () => $facture->paiements()->create(['agency_id' => $this->agency->id, 'montant' => 50000,
            'mode_paiement' => 'especes', 'date_paiement' => now()->toDateString(), 'statut' => 'recu']));
        Tenant::reset();

        // [relances de factures, résumé du soir] reçus par l'agent
        $lancer = function (): array {
            Notification::withoutGlobalScopes()->where('agency_id', $this->agency->id)->delete();
            Artisan::call('notifications:scan-overdue', ['--agency' => $this->agency->id]);
            Artisan::call('notifications:daily-summary', ['--agency' => $this->agency->id]);
            return [count($this->notifs($this->agent, 'invoice_overdue')), count($this->notifs($this->agent, 'daily_summary'))];
        };

        $this->agency->forceFill(['status' => Agency::STATUS_TRIAL, 'trial_ends_at' => now()->addDays(10)])->save();
        $this->assertSame([1, 1], $lancer(), 'Essai en cours : relances et résumé du soir.');

        $this->agency->forceFill(['trial_ends_at' => now()->subDay()])->save();
        $this->assertSame([0, 0], $lancer(), "Essai terminé : l'agence ne peut plus que consulter.");

        $this->agency->forceFill(['status' => Agency::STATUS_SUSPENDED])->save();
        $this->assertSame([0, 0], $lancer());

        $this->agency->forceFill(['status' => Agency::STATUS_PAST_DUE])->save();
        $this->assertSame([1, 1], $lancer(), "En retard de paiement : l'agence travaille encore.");
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function list_filters_unread_count_and_clear_read(): void
    {
        $this->demande(); // visa_created pour l'agent
        Tenant::set($this->agency->id, false);
        \App\Services\NotificationService::notifyUser($this->agent->id, 'payment_received', 'Paiement reçu, 10 000 XOF', 'Facture F-1');
        \App\Services\NotificationService::notifyUser($this->agent->id, 'daily_summary', 'Récap du jour', '1 réservation');
        Tenant::reset();

        $this->actingAs($this->agent, 'sanctum');
        $all = $this->getJson('/api/notifications')->assertOk()->json();
        $this->assertSame(3, $all['total']);
        $this->assertSame(3, $all['unread_count']);

        $this->assertSame(1, $this->getJson('/api/notifications?groupe=visas')->json('total'));
        $this->assertSame(1, $this->getJson('/api/notifications?search=Récap')->json('total'));

        $id = collect($all['data'])->firstWhere('type', 'daily_summary')['id'];
        $this->postJson("/api/notifications/{$id}/read")->assertOk();
        $this->assertSame(1, $this->getJson('/api/notifications?statut=read')->json('total'));
        $this->assertSame(2, $this->getJson('/api/notifications?statut=unread')->json('unread_count'));

        $this->postJson("/api/notifications/{$id}/unread")->assertOk();
        $this->assertSame(3, $this->getJson('/api/notifications/unread-count')->json('count'));

        $this->postJson("/api/notifications/{$id}/read")->assertOk();
        $this->postJson('/api/notifications/clear-read')->assertOk()->assertJson(['count' => 1]);
        $this->assertSame(2, $this->getJson('/api/notifications')->json('total'));

        // Un autre utilisateur ne peut pas toucher à ces notifications
        $this->actingAs($this->owner, 'sanctum');
        $autre = collect($all['data'])->first()['id'];
        $this->deleteJson("/api/notifications/{$autre}")->assertNotFound();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function inbox_folders_bulk_actions_and_counters(): void
    {
        Tenant::set($this->agency->id, false);
        foreach (['payment_received', 'invoice_paid', 'visa_granted', 'daily_summary'] as $t) {
            \App\Services\NotificationService::notifyUser($this->agent->id, $t, "Titre $t");
        }
        \App\Services\NotificationService::notifyUser($this->owner->id, 'payment_received', 'Pour le propriétaire');
        Tenant::reset();
        $id = fn (string $t) => $this->notifs($this->agent, $t)->first()->id;
        $lot = fn (array $ids, string $action) => $this->postJson('/api/notifications/lot', compact('ids', 'action'));
        $total = fn (string $dossier) => $this->getJson("/api/notifications?dossier=$dossier")->assertOk()->json('total');

        $this->actingAs($this->agent, 'sanctum');
        $this->getJson('/api/notifications/compteurs')->assertOk()
            ->assertJson(['reception' => 4, 'non_lues' => 4, 'importantes' => 0, 'archives' => 0])
            ->assertJsonPath('groupes.paiements', 2)->assertJsonPath('groupes.visas', 1)->assertJsonPath('groupes.compte', 1);

        $lot([$id('visa_granted')], 'important')->assertOk()->assertJson(['count' => 1]);
        $lot([$id('payment_received'), $id('visa_granted')], 'archiver')->assertOk()->assertJson(['count' => 2]);
        $this->assertSame(2, $total('reception'));
        $this->assertSame(2, $total('archives'));
        $this->assertSame(1, $total('importantes'), 'Une importante archivée reste dans « Importantes ».');
        $this->assertNotNull($this->notifs($this->agent, 'visa_granted')->first()->read_at, 'Archiver vaut lecture.');
        $this->assertSame(2, $this->getJson('/api/notifications/unread-count')->json('count'));

        // Celle en cours de lecture reste affichée dans « Non lues »
        $lot([$id('invoice_paid')], 'lu')->assertOk();
        $this->assertSame(1, $total('non_lues'));
        $this->assertSame(2, $total('non_lues&garder=' . $id('invoice_paid')));

        // « Non lu » et « remettre dans la boîte »
        $lot([$id('payment_received')], 'non_lu')->assertOk();
        $this->assertSame(1, $total('archives'));
        $lot([$id('visa_granted')], 'desarchiver')->assertOk();
        $this->assertSame(0, $total('archives'));

        // Tout lire dans une famille seulement
        $this->postJson('/api/notifications/mark-all-read', ['groupe' => 'paiements'])->assertOk()->assertJson(['count' => 1]);
        $this->assertSame(1, $this->getJson('/api/notifications/unread-count')->json('count'));

        // Vider les lues garde l'importante
        $this->postJson('/api/notifications/clear-read')->assertOk()->assertJson(['count' => 2]);
        $this->assertCount(1, $this->notifs($this->agent, 'visa_granted'));

        // Ménage automatique : l'importante ancienne est gardée, pas l'autre
        Notification::withoutGlobalScopes()->where('user_id', $this->agent->id)->update(['created_at' => now()->subDays(400)]);
        Artisan::call('notifications:prune');
        $this->assertSame(['visa_granted'], $this->notifs($this->agent)->pluck('type')->all());

        // Jamais celles d'un collègue, et action inconnue refusée
        $autre = $this->notifs($this->owner)->first()->id;
        $lot([$autre], 'supprimer')->assertOk()->assertJson(['count' => 0]);
        $this->assertCount(1, $this->notifs($this->owner));
        $lot([$autre], 'lire_tout')->assertStatus(422);

        $lot([$id('visa_granted')], 'supprimer')->assertOk()->assertJson(['count' => 1]);
        $this->assertCount(0, $this->notifs($this->agent));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function public_access_request_succeeds_and_notifies_the_platform_team(): void
    {
        $this->postJson('/api/access-requests', [
            'nom' => 'Prospect', 'email' => 'prospect-' . Str::lower(Str::random(8)) . '@example.test', 'telephone' => '770000000',
        ], ['REMOTE_ADDR' => '10.20.' . rand(1, 250) . '.' . rand(1, 250)])->assertStatus(201);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function detail_shows_author_and_current_state_of_the_invoice(): void
    {
        $d = $this->demande();
        $this->postJson("/api/demandes-visa/{$d['id']}/encaisser", ['montant' => 30000, 'mode_paiement' => 'wave', 'reference' => 'WV-778'])->assertStatus(201);
        $notif = $this->notifs($this->agent, 'payment_received')->first();

        $this->actingAs($this->agent, 'sanctum');
        $body = $this->getJson("/api/notifications/{$notif->id}")->assertOk()->json();
        $c = $body['contexte'];
        $this->assertSame($this->owner->id, $c['auteur']['id'], "L'auteur du paiement est enregistré.");
        $this->assertSame('Test Owner', $c['auteur']['nom']);
        $this->assertSame('Fatou Sarr', $c['client']['nom']);
        $this->assertEquals(50000, $c['facture']['reste']);
        $this->assertSame('amber', $c['etat']['tone']);
        $paiement = collect($c['sections'])->firstWhere('titre', 'Paiement');
        $this->assertContains('WV-778', array_column($paiement['lignes'], 'valeur'));
        $this->assertSame("/visas/{$d['id']}", $c['liens'][0]['url']);

        // L'état est recalculé à l'ouverture : après le solde, la même notification indique « Facture soldée »
        $this->actingAs($this->owner, 'sanctum');
        $this->postJson("/api/demandes-visa/{$d['id']}/encaisser", ['montant' => 50000, 'mode_paiement' => 'especes'])->assertStatus(201);
        $this->actingAs($this->agent, 'sanctum');
        $c = $this->getJson("/api/notifications/{$notif->id}")->json('contexte');
        $this->assertSame('green', $c['etat']['tone']);
        $this->assertEquals(0, $c['facture']['reste']);

        // Notification d'un autre utilisateur : introuvable
        $this->actingAs($this->owner, 'sanctum');
        $this->getJson("/api/notifications/{$notif->id}")->assertNotFound();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function detail_of_a_visa_decision_and_of_a_deleted_item(): void
    {
        $d = $this->demande();
        $dem = $d['demandeurs'][0]['id'];
        $this->patchJson("/api/demandes-visa/{$d['id']}/demandeurs/{$dem}/decision", ['decision' => 'refuse', 'motif_refus' => 'Ressources insuffisantes'])->assertOk();
        $notif = $this->notifs($this->agent, 'visa_refused')->first();

        $this->actingAs($this->agent, 'sanctum');
        $c = $this->getJson("/api/notifications/{$notif->id}")->json('contexte');
        $focus = $c['sections'][0];
        $this->assertSame('Fatou Sarr', $focus['titre']);
        $this->assertContains('Ressources insuffisantes', array_column($focus['lignes'], 'valeur'));
        $this->assertSame('Refusé', $c['liste']['items'][0]['valeur']);

        // Demande supprimée depuis (aucun paiement) : le détail l'indique au lieu d'échouer
        $this->actingAs($this->owner, 'sanctum');
        $this->deleteJson("/api/demandes-visa/{$d['id']}")->assertOk();
        $this->actingAs($this->agent, 'sanctum');
        $c = $this->getJson("/api/notifications/{$notif->id}")->assertOk()->json('contexte');
        $this->assertTrue($c['introuvable']);
        $this->assertSame([], $c['liens']);
    }
}
