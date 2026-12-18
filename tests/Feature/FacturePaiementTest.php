<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Factures et paiements : l'argent est compté une fois, jamais trop, et ne disparaît pas. */
class FacturePaiementTest extends TestCase
{
    private User $owner;
    private User $agent;
    private Client $c;
    private Agency $agence;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        [$this->agence, $this->owner, $this->agent, $this->c] = $this->agence();
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(): array
    {
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $a = Agency::create(['name' => 'Fac ' . Str::random(4), 'slug' => 'fac-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'phone' => '338000000',
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $mk = fn ($r) => User::create(['agency_id' => $a->id, 'nom' => $r, 'prenom' => 'T', 'role' => $r, 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password')]);
        Tenant::set($a->id, false);
        $c = Client::create(['nom' => 'Diop', 'prenom' => 'Awa', 'telephone' => '+221 77 000 00 11']);
        Tenant::reset();

        return [$a, $mk('owner'), $mk('agent'), $c];
    }

    /** @return array{id:int, f:int} */
    private function resa(float $prix = 100000, array $o = []): array
    {
        $r = $this->postJson('/api/reservations', $o + ['type' => 'hotel', 'client_id' => $this->c->id, 'nombre_personnes' => 1, 'montant_total' => $prix,
            'hotel_details' => ['etablissement' => 'H', 'date_arrivee' => '2027-01-10', 'date_depart' => '2027-01-13']])->assertCreated();

        return ['id' => $r->json('id'), 'f' => (int) Facture::withoutGlobalScopes()->where('reservation_id', $r->json('id'))->value('id')];
    }

    private function payer(int $f, float $m, array $o = [])
    {
        return $this->postJson("/api/factures/{$f}/paiements", $o + ['montant' => $m, 'mode_paiement' => 'especes']);
    }

    /** [statut, total, payé net] */
    private function etat(int $f): array
    {
        $x = Facture::withoutGlobalScopes()->find($f);

        return [$x->statut, (float) $x->montant_total, (float) Paiement::withoutGlobalScopes()->where('facture_id', $f)->where('statut', 'recu')->sum('montant')];
    }

    private function avoir(): float
    {
        return (float) $this->getJson("/api/clients/{$this->c->id}/solde-avoir")->json('solde');
    }

    private function reste(): float
    {
        return (float) $this->getJson('/api/dashboard')->json('kpis.reste_a_encaisser');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function never_more_than_what_is_due_and_a_double_click_counts_once(): void
    {
        $r = $this->resa();
        $this->payer($r['f'], 150000)->assertStatus(422)->assertJsonPath('code', 'trop_percu')->assertJsonPath('reste', 100000);
        $this->payer($r['f'], 60000)->assertCreated();
        $this->payer($r['f'], 60000)->assertStatus(422);
        $this->payer($r['f'], 20000)->assertCreated();
        $this->payer($r['f'], 20000)->assertStatus(422)->assertJsonPath('code', 'paiement_identique');
        $this->payer($r['f'], 20000, ['reference' => 'second'])->assertCreated();
        $this->assertSame(['paye_totalement', 100000.0, 100000.0], $this->etat($r['f']));
        $this->payer($r['f'], 1)->assertStatus(422)->assertJsonPath('message', 'Cette facture est déjà soldée.');

        $r = $this->resa();
        $this->postJson("/api/reservations/{$r['id']}/encaisser", ['montant' => 100001, 'mode_paiement' => 'wave'])->assertStatus(422);
        $this->payer($r['f'], 100, ['date_paiement' => now()->addDays(3)->toDateString()])->assertStatus(422);
        $this->payer($r['f'], 100, ['statut' => 'annule'])->assertStatus(422);
        $v = $this->postJson('/api/demandes-visa', ['client_id' => $this->c->id, 'pays_destination' => 'France', 'frais_consulaires' => 10000, 'demandeurs' => [['nom' => 'X']]])->json();
        $this->postJson("/api/demandes-visa/{$v['id']}/encaisser", ['montant' => 50000, 'mode_paiement' => 'wave'])->assertStatus(422);
        $this->postJson("/api/demandes-visa/{$v['id']}/encaisser", ['montant' => 10000, 'mode_paiement' => 'wave'])->assertCreated()->assertJsonPath('reste', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function only_managers_correct_money_and_nothing_is_erased(): void
    {
        $r = $this->resa();
        $p = $this->payer($r['f'], 40000)->json('paiement.id');
        $this->actingAs($this->agent, 'sanctum');
        $this->putJson("/api/paiements/{$p}", ['montant' => 1])->assertStatus(403);
        $this->deleteJson("/api/paiements/{$p}")->assertStatus(403);
        $this->postJson("/api/paiements/{$p}/annuler", ['motif' => 'x'])->assertStatus(403);
        $this->postJson("/api/factures/{$r['f']}/annuler")->assertStatus(403);
        $this->deleteJson("/api/factures/{$r['f']}")->assertStatus(403);
        $this->deleteJson("/api/reservations/{$r['id']}")->assertStatus(403);
        $this->assertSame(40000.0, $this->etat($r['f'])[2]);
        $this->payer($r['f'], 10000, ['mode_paiement' => 'wave'])->assertCreated();

        $this->actingAs($this->owner, 'sanctum');
        $this->postJson("/api/paiements/{$p}/annuler", [])->assertStatus(422);
        $this->postJson("/api/paiements/{$p}/annuler", ['motif' => 'Saisi deux fois'])->assertOk()->assertJsonPath('paiement.statut', 'annule');
        $this->postJson("/api/paiements/{$p}/annuler", ['motif' => 'encore'])->assertStatus(422);
        $this->putJson("/api/paiements/{$p}", ['montant' => 5])->assertStatus(422);
        $this->assertSame(['paye_partiellement', 100000.0, 10000.0], $this->etat($r['f']));
        $this->assertSame('Saisi deux fois', Paiement::withoutGlobalScopes()->find($p)->motif_annulation);
        // Facture émise : jamais effacée, et pas annulable avec de l'argent
        $this->deleteJson("/api/factures/{$r['f']}?force=1")->assertStatus(422);
        $this->postJson("/api/factures/{$r['f']}/annuler")->assertStatus(422);
        $this->deleteJson("/api/reservations/{$r['id']}")->assertStatus(422);
        // Émettre une facture payée ne l'efface plus
        $this->postJson("/api/factures/{$r['f']}/emettre")->assertOk();
        $this->assertSame('paye_partiellement', $this->etat($r['f'])[0]);
        // Le numéro d'une facture annulée n'est pas réattribué, et la réservation peut être refacturée
        $a = $this->resa();
        $n = Facture::withoutGlobalScopes()->find($a['f'])->numero;
        $this->postJson("/api/factures/{$a['f']}/annuler", ['motif' => 'Erreur'])->assertOk()->assertJsonPath('facture.etat', 'annulee');
        $this->payer($a['f'], 10)->assertStatus(422)->assertJsonPath('message', 'Cette facture est annulée.');
        $this->postJson("/api/reservations/{$a['id']}/encaisser", ['montant' => 100000, 'mode_paiement' => 'wave'])->assertCreated();
        $neuve = Facture::withoutGlobalScopes()->where('reservation_id', $a['id'])->latest('id')->first();
        $this->assertNotSame($n, $neuve->numero);
        $this->assertSame('paye_totalement', $neuve->statut);
        $this->assertSame(['annule', 100000.0, 0.0], $this->etat($a['f']));
        // Une seule facture par réservation
        $this->postJson('/api/factures', ['reservation_id' => $a['id']])->assertOk()->assertJsonPath('id', $neuve->id);
        $this->postJson('/api/factures', ['numero' => 'X', 'statut' => 'payee', 'total' => 5])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_invoice_follows_the_price(): void
    {
        $r = $this->resa();
        $this->payer($r['f'], 100000);
        $this->putJson("/api/reservations/{$r['id']}", ['montant_total' => 180000, 'montant_sous_total' => 180000])->assertOk();
        $this->assertSame(['paye_partiellement', 180000.0, 100000.0], $this->etat($r['f']));
        $this->assertSame(80000.0, $this->reste());
        $this->putJson("/api/reservations/{$r['id']}", ['montant_total' => 90000, 'notes' => 'perdu'])->assertStatus(422);
        $x = Reservation::withoutGlobalScopes()->find($r['id']);
        $this->assertSame([180000.0, null], [(float) $x->montant_total, $x->notes]);
        $this->putJson("/api/reservations/{$r['id']}", ['montant_total' => 100000])->assertOk();
        $this->assertSame('paye_totalement', $this->etat($r['f'])[0]);
        $this->assertSame(0.0, $this->reste());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function cancelling_gives_the_money_back_exactly_once(): void
    {
        $r = $this->resa();
        $this->payer($r['f'], 60000);
        $this->postJson("/api/reservations/{$r['id']}/annuler")->assertStatus(422)->assertJsonPath('code', 'retour_requis')->assertJsonPath('montant', 60000);
        $this->putJson("/api/reservations/{$r['id']}", ['statut' => 'annulee'])->assertStatus(422);
        $this->postJson("/api/reservations/{$r['id']}/annuler", ['penalite' => 200000, 'retour' => 'avoir'])->assertStatus(422);
        $this->assertSame('confirmee', Reservation::withoutGlobalScopes()->find($r['id'])->statut);
        $this->postJson("/api/reservations/{$r['id']}/penalize", ['type' => 'annulation', 'montant' => 10000, 'traitement' => 'deduit_avoir', 'cancel' => true])->assertCreated();
        $this->assertSame(['paye_totalement', 10000.0, 10000.0], $this->etat($r['f']));
        $this->assertSame(50000.0, $this->avoir());
        $this->assertSame(0.0, $this->reste());
        // Même montant sur le tableau de bord et dans les paiements
        $this->assertEquals([10000, 10000], [$this->getJson('/api/dashboard')->json('kpis.encaisse_mois'), $this->getJson('/api/paiements')->json('totaux.encaisse')]);
        $this->payer($r['f'], 10)->assertStatus(422);
        $this->postJson("/api/reservations/{$r['id']}/annuler")->assertStatus(422);
        foreach (Paiement::withoutGlobalScopes()->where('facture_id', $r['f'])->pluck('id') as $p) {
            $this->postJson("/api/paiements/{$p}/annuler", ['motif' => 'non'])->assertStatus(422);
        }

        // Remboursement total : la facture disparaît du dû, l'argent sort
        $r = $this->resa();
        $this->payer($r['f'], 60000);
        $this->postJson("/api/reservations/{$r['id']}/annuler", ['retour' => 'remboursement'])->assertStatus(422);
        $this->postJson("/api/reservations/{$r['id']}/annuler", ['retour' => 'remboursement', 'mode_remboursement' => 'wave', 'motif' => 'Malade'])->assertOk()->assertJsonPath('statut', 'annulee');
        $this->assertSame(['annule', 100000.0, 0.0], $this->etat($r['f']));
        $this->assertSame(50000.0, $this->avoir(), 'Pas d\'avoir en plus.');

        // Pénalité plus forte que le versé : le reste de la pénalité est dû, et seulement lui
        $r = $this->resa();
        $this->payer($r['f'], 5000);
        $this->postJson("/api/reservations/{$r['id']}/annuler", ['penalite' => 20000])->assertOk();
        $this->assertSame(['paye_partiellement', 20000.0, 5000.0], $this->etat($r['f']));
        $this->assertSame(15000.0, $this->reste());
        $this->assertEquals(15000, $this->getJson("/api/clients/{$this->c->id}/resume")->json('finances.reste'));
        $this->postJson("/api/reservations/{$r['id']}/encaisser", ['montant' => 15000, 'mode_paiement' => 'wave'])->assertCreated();
        $this->assertSame(0.0, $this->reste());

        // Rien payé
        $r = $this->resa();
        $this->postJson("/api/reservations/{$r['id']}/annuler")->assertOk();
        $this->assertSame('annule', $this->etat($r['f'])[0]);
        $this->postJson("/api/reservations/{$r['id']}/encaisser", ['montant' => 5, 'mode_paiement' => 'wave'])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_paid_by_credit_invoice_gives_the_credit_back(): void
    {
        $this->postJson('/api/avoirs', ['client_id' => $this->c->id, 'type' => 'depot', 'montant' => 30000])->assertCreated();
        $r = $this->resa();
        $p = $this->payer($r['f'], 30000, ['mode_paiement' => 'avoir'])->assertCreated()->json('paiement.id');
        $this->assertSame(0.0, $this->avoir());
        $this->postJson("/api/paiements/{$p}/annuler", ['motif' => 'Erreur'])->assertOk();
        $this->assertSame(30000.0, $this->avoir());
        $this->payer($r['f'], 25000, ['mode_paiement' => 'avoir'])->assertCreated();
        $this->postJson("/api/reservations/{$r['id']}/annuler", ['retour' => 'avoir'])->assertOk();
        $this->assertSame(30000.0, $this->avoir());
        // Les règlements par avoir ne gonflent pas l'argent encaissé
        $t = $this->getJson('/api/paiements')->json('totaux');
        $this->assertEquals([0, 0], [$t['encaisse'], $t['avoir']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_separate_penalty_never_takes_the_stay_payment(): void
    {
        $r = $this->resa();
        $this->postJson("/api/reservations/{$r['id']}/penalize", ['type' => 'modification', 'montant' => 10000, 'traitement' => 'deduit_avoir'])->assertStatus(422);
        $pen = $this->postJson("/api/reservations/{$r['id']}/penalize", ['type' => 'modification', 'montant' => 10000])->assertCreated()->json('penalite');
        $this->assertSame(110000.0, $this->reste());
        $this->postJson("/api/reservations/{$r['id']}/encaisser", ['montant' => 100000, 'mode_paiement' => 'wave'])->assertCreated();
        $this->assertSame('paye_totalement', $this->etat($r['f'])[0]);
        $this->assertSame(['emis', 10000.0, 0.0], $this->etat($pen['facture_id']));
        $this->postJson("/api/reservations/{$r['id']}/encaisser", ['montant' => 10000, 'mode_paiement' => 'wave'])->assertCreated();
        $this->assertSame('paye_totalement', $this->etat($pen['facture_id'])[0]);
        $this->deleteJson("/api/penalites/{$pen['id']}")->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function cancelling_a_visa_follows_the_same_rule(): void
    {
        $v = $this->postJson('/api/demandes-visa', ['client_id' => $this->c->id, 'pays_destination' => 'France', 'frais_consulaires' => 40000, 'demandeurs' => [['nom' => 'X']]])->json();
        $this->postJson("/api/demandes-visa/{$v['id']}/encaisser", ['montant' => 40000, 'mode_paiement' => 'wave'])->assertCreated();
        $this->putJson("/api/demandes-visa/{$v['id']}", ['frais_consulaires' => 10000])->assertStatus(422);
        $this->patchJson("/api/demandes-visa/{$v['id']}/statut", ['statut' => 'annule'])->assertStatus(422)->assertJsonPath('code', 'retour_requis');
        $this->patchJson("/api/demandes-visa/{$v['id']}/statut", ['statut' => 'annule', 'penalite' => 15000, 'retour' => 'avoir'])->assertOk();
        $this->assertSame(['paye_totalement', 15000.0, 15000.0], $this->etat($v['facture']['id']));
        $this->assertSame(25000.0, $this->avoir());
        $this->postJson("/api/demandes-visa/{$v['id']}/encaisser", ['montant' => 5, 'mode_paiement' => 'wave'])->assertStatus(422);
        // Rouvert : il redevient dû à son prix, la pénalité gardée compte
        $this->patchJson("/api/demandes-visa/{$v['id']}/statut", ['statut' => 'constitution'])->assertOk();
        $this->assertSame(['paye_partiellement', 40000.0, 15000.0], $this->etat($v['facture']['id']));
        $this->assertSame(25000.0, $this->reste());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function one_amount_due_on_every_screen(): void
    {
        $a = $this->resa(100000);
        $this->payer($a['f'], 30000);
        $b = $this->resa(50000);
        $v = $this->postJson('/api/demandes-visa', ['client_id' => $this->c->id, 'pays_destination' => 'France', 'frais_consulaires' => 20000, 'demandeurs' => [['nom' => 'X']]])->json();
        // Une réservation reprise sans facture n'est pas due, mais elle est montrée
        $s = $this->resa(900000);
        Facture::withoutGlobalScopes()->whereKey($s['f'])->delete();

        $this->assertSame(140000.0, $this->reste());
        $this->assertEquals(140000, $this->getJson('/api/factures')->json('totaux.reste'));
        $this->assertEquals(140000, $this->getJson('/api/clients?resume=1')->json('data.0.reste'));
        $f = $this->getJson("/api/clients/{$this->c->id}/resume")->json();
        $this->assertEquals([140000, 3], [$f['finances']['reste'], $f['a_regler']['total']]);
        $this->assertEquals(140000, collect($f['a_regler']['elements'])->sum('reste'));
        $l = $this->getJson('/api/reservations?per_page=50')->json();
        $this->assertEquals([120000, 2], [$l['impayes']['reste'], $l['impayes']['nombre']]);
        $this->assertEquals([900000, 1], [$l['sans_facture']['montant'], $l['sans_facture']['nombre']]);
        $this->assertSame([$s['id']], array_column($this->getJson('/api/reservations?sans_facture=1')->json('data'), 'id'));
        $this->assertEquals(20000, $this->getJson('/api/demandes-visa')->json('impayes.reste'));
        $this->assertEquals([900000, 1], array_values(array_reverse($this->getJson('/api/dashboard')->json('kpis.sans_facture'))));
        $this->assertSame($s['id'], $this->getJson('/api/factures/non-facturees')->json('data.0.id'));
        $this->postJson('/api/factures', ['reservation_id' => $s['id']])->assertCreated()->assertJsonPath('etat', 'impayee');
        $this->assertSame(1040000.0, $this->reste());
        $this->assertSame(0, $this->getJson('/api/factures/non-facturees')->json('total'));
        $this->assertNotNull($v);
        $this->assertNotNull($b);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function lists_search_by_client_and_count_everything(): void
    {
        $a = $this->resa();
        $this->payer($a['f'], 40000);
        $b = $this->resa();
        $this->payer($b['f'], 100000, ['mode_paiement' => 'wave', 'reference' => 'WV-77']);
        $c = $this->resa();
        Facture::withoutGlobalScopes()->whereKey($c['f'])->update(['date_facture' => now()->subDays(20)->toDateString()]);
        foreach (['Awa Diop', 'diop awa', '770000011', '+221 77 000 00 11'] as $s) {
            $this->assertSame(3, $this->getJson('/api/factures?search=' . urlencode($s))->json('total'), $s);
            $this->assertSame(2, $this->getJson('/api/paiements?search=' . urlencode($s))->json('total'), $s);
        }
        $this->assertSame(0, $this->getJson('/api/factures?search=' . urlencode('Awa Fall'))->json('total'));
        $this->assertSame(1, $this->getJson('/api/paiements?search=WV-77')->json('total'));
        $r = $this->getJson('/api/factures?per_page=1')->json();
        $this->assertSame(['a_regler' => 2, 'impayee' => 1, 'partielle' => 1, 'a_relancer' => 1, 'payee' => 1, 'annulee' => 0, 'brouillon' => 0], $r['counts']);
        $this->assertEquals([300000, 140000, 160000], [$r['totaux']['total'], $r['totaux']['paye'], $r['totaux']['reste']]);
        foreach (['etat=impayee' => $c['f'], 'statut=impayee' => $c['f'], 'etat=a_relancer' => $c['f'], 'statut=payee' => $b['f'], 'etat=partielle' => $a['f']] as $q => $id) {
            $this->assertSame([$id], array_column($this->getJson("/api/factures?{$q}")->json('data'), 'id'), $q);
        }
        $this->assertSame(2, $this->getJson('/api/factures?follow=1')->json('total'));
        $this->assertSame('Awa Diop', $this->getJson('/api/factures')->json('data.0.client.nom'));
        $this->patchJson("/api/factures/{$c['f']}", ['due_date' => now()->addDays(5)->toDateString()])->assertOk();
        $this->assertSame(0, $this->getJson('/api/factures?etat=a_relancer')->json('total'), 'Échéance pas encore passée.');
        $this->getJson('/api/factures?per_page=-5')->assertOk();

        $p = $this->getJson('/api/paiements')->json();
        $this->assertEquals([140000, 'Awa Diop'], [$p['totaux']['encaisse'], $p['data'][0]['client']]);
        $this->assertSame('T owner', $p['data'][0]['par']);
        $this->assertSame(1, $this->getJson('/api/paiements?mode_paiement=wave')->json('total'));
        foreach (['/api/paiements/export', '/api/factures/export?etat=a_regler'] as $u) {
            $this->assertStringContainsString('spreadsheetml', $this->get($u)->assertOk()->headers->get('content-type'));
        }
        $this->assertSame('application/pdf', $this->get("/api/paiements/{$p['data'][0]['id']}/recu")->assertOk()->headers->get('content-type'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_pdf_never_shows_cost_fees_or_passports(): void
    {
        $r = $this->resa(100000, ['montant_sous_total' => 80000, 'montant_taxes' => 20000]);
        Reservation::withoutGlobalScopes()->find($r['id'])->participants()->create(['nom' => 'Sow', 'passport' => 'A99SECRET', 'remarques' => 'NOTE INTERNE', 'role' => 'passenger']);
        $this->payer($r['f'], 100000);
        $f = Facture::withoutGlobalScopes()->with(['reservation.client', 'reservation.participants', 'paiements'])->find($r['f']);
        $rendu = fn ($f, $paye) => html_entity_decode(preg_replace('/\s+/', ' ', strip_tags(preg_replace('#<style.*?</style>#s', '', view('pdf.facture', ['facture' => $f, 'logoPath' => null, 'agency' => $this->agence,
            'pay' => ['paid' => $paye, 'remaining' => $f->montant_total - $paye, 'percent' => 100]])->render()))));
        // L'état de la facture ne s'écrit que si l'agence le demande ; les montants, toujours
        $t = $rendu($f, 100000);
        $this->assertStringNotContainsString('PAYÉE', $t);
        $this->assertStringContainsString('Soldée', $t);
        $this->agence->update(['facture_afficher_statut' => true]);
        $t = $rendu($f, 100000);
        foreach (['80 000', '20 000', 'A99SECRET', 'NOTE INTERNE', 'TVA 2', 'PAYE_TOTALEMENT', 'Sous-total'] as $interdit) {
            $this->assertStringNotContainsString($interdit, $t);
        }
        $this->assertStringContainsString('PAYÉE', $t);
        $f->update(['due_date' => '2027-03-01']);
        Paiement::withoutGlobalScopes()->where('facture_id', $f->id)->update(['statut' => 'annule']);
        \App\Observers\PaiementObserver::syncStatut($f);
        $t = $rendu($f->fresh(['reservation.client', 'reservation.participants', 'paiements']), 0);
        $this->assertStringContainsString('01/03/2027', $t);
        $this->assertStringContainsString('À RÉGLER', $t);
        $this->assertSame('application/pdf', $this->get("/api/factures/{$f->id}/pdf")->assertOk()->headers->get('content-type'));
        $this->post("/api/factures/{$f->id}/pdf")->assertOk();
        $this->assertNull($f->fresh()->pdf_path, 'Plus de copie dans un dossier public.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_repair_command_cancels_empty_doubles_only(): void
    {
        $mk = fn (int $rid, float $m) => Facture::withoutGlobalScopes()->create(['agency_id' => $this->agence->id, 'reservation_id' => $rid, 'numero' => 'DBL-' . Str::random(8), 'date_facture' => now(), 'montant_total' => $m, 'statut' => 'emis'])->id;
        $a = $this->resa();
        $double = $mk($a['id'], 100000);
        $this->payer($a['f'], 40000);
        Facture::withoutGlobalScopes()->whereKey($a['f'])->update(['statut' => 'emis']);
        $b = $this->resa();
        $autre = $mk($b['id'], 55000);
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('factures:reparer', ['--agence' => $this->agence->id]));
        $this->assertSame('emis', $this->etat($double)[0], 'Lecture seule.');
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('factures:reparer', ['--agence' => $this->agence->id, '--appliquer' => true]));
        $this->assertSame(['annule', 'paye_partiellement', 'emis', 'emis'], [$this->etat($double)[0], $this->etat($a['f'])[0], $this->etat($b['f'])[0], $this->etat($autre)[0]]);
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('factures:reparer', ['--agence' => $this->agence->id, '--appliquer' => true]));
        $this->assertSame(2, Facture::withoutGlobalScopes()->where('reservation_id', $a['id'])->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function another_agency_sees_and_touches_nothing(): void
    {
        $r = $this->resa();
        $p = $this->payer($r['f'], 40000)->json('paiement.id');
        [, $autre] = $this->agence();
        Tenant::reset();
        $this->actingAs($autre, 'sanctum');
        foreach (['/api/factures', '/api/paiements', '/api/factures/non-facturees'] as $u) {
            $this->assertSame(0, $this->getJson($u . '?search=Diop')->assertOk()->json('total'));
        }
        $this->payer($r['f'], 10)->assertNotFound();
        $this->postJson("/api/paiements/{$p}/annuler", ['motif' => 'x'])->assertNotFound();
        $this->get("/api/paiements/{$p}/recu", ['Accept' => 'application/json'])->assertNotFound();
        $this->patchJson("/api/factures/{$r['f']}", ['due_date' => '2027-01-01'])->assertNotFound();
        $this->postJson('/api/factures', ['reservation_id' => $r['id']])->assertStatus(422);
        $this->assertSame(0.0, $this->reste());
    }
}
