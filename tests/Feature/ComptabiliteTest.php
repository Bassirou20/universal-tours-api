<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\ClotureMois;
use App\Models\DemandeVisa;
use App\Models\Depense;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\Participant;
use App\Models\Reservation;
use App\Models\User;
use App\Services\CompteResultat;
use App\Services\ImportVentes;
use App\Support\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * 2026-12-30 : le comptable complète les prix d'achat sans toucher au prix du client, clôture un
 * mois vérifié, et sort le compte de résultat par mois et par année.
 */
class ComptabiliteTest extends TestCase
{
    private Agency $a;
    private User $owner;
    private User $agent;
    private User $comptable;
    private Client $c;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:00:00');
        Tenant::reset();
        [$this->a, $this->owner, $this->agent, $this->comptable, $this->c] = $this->agence();
        $this->actingAs($this->comptable, 'sanctum');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(array $o = []): array
    {
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $a = Agency::create($o + ['name' => 'Résultat ' . Str::random(4), 'slug' => 'resultat-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'phone' => '338000000',
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addYear()]);
        $mk = fn ($r) => User::create(['agency_id' => $a->id, 'nom' => $r, 'prenom' => 'T', 'role' => $r, 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password')]);
        $users = [$mk('owner'), $mk('agent'), $mk('comptable')];
        Tenant::set($a->id, false);
        $c = Client::create(['nom' => 'Diop', 'prenom' => 'Awa', 'telephone' => '+221 77 000 00 11']);
        Tenant::reset();

        return [$a, ...$users, $c];
    }

    /** Exécuter en étant cet utilisateur, puis revenir au comptable. */
    private function en(User $u, callable $f)
    {
        $this->actingAs($u, 'sanctum');
        try {
            return $f();
        } finally {
            $this->actingAs($this->comptable, 'sanctum');
        }
    }

    /** Vente enregistrée le jour donné, avec sa facture. */
    private function vente(string $jour, array $o = []): Reservation
    {
        $avant = now();
        Carbon::setTestNow($jour . ' 09:00:00');
        $id = $this->en($this->owner, fn () => $this->postJson('/api/reservations', array_filter($o + ['type' => 'hotel', 'client_id' => $this->c->id, 'nombre_personnes' => 1, 'montant_total' => 100000,
            'hotel_details' => ['etablissement' => 'Hôtel Teranga', 'date_arrivee' => '2027-01-10', 'date_depart' => '2027-01-13']], fn ($v) => $v !== null))->assertCreated()->json('id'));
        Carbon::setTestNow($avant);

        return Reservation::withoutGlobalScopes()->find($id);
    }

    private function billet(string $jour, float $achat, float $frais, array $o = []): Reservation
    {
        return $this->vente($jour, $o + ['type' => 'billet_avion', 'montant_sous_total' => $achat, 'montant_taxes' => $frais, 'montant_total' => $achat + $frais, 'hotel_details' => null,
            'flight_details' => ['ville_depart' => 'Dakar', 'ville_arrivee' => 'Paris'], 'passenger_is_client' => true]);
    }

    private function facture(Reservation $r): Facture
    {
        return Facture::withoutGlobalScopes()->where('reservation_id', $r->id)->latest('id')->first();
    }

    private function depense(string $jour, string $categorie, float $montant, array $o = []): int
    {
        return $this->postJson('/api/depenses', $o + ['date_depense' => $jour, 'categorie' => $categorie, 'libelle' => 'D', 'montant' => $montant, 'statut' => 'paye'])->assertCreated()->json('id');
    }

    // ── Prix d'achat ─────────────────────────────────────────────────────────

    #[Test]
    public function the_accountant_fills_the_purchase_price_without_touching_what_the_client_pays(): void
    {
        $r = $this->vente('2026-12-02');
        $liste = $this->getJson('/api/rapports/prix-achat')->assertOk()->assertJsonPath('total', 1)->json('data.0');
        $this->assertSame([$r->id, null, 100000], [$liste['id'], $liste['prix_achat'], (int) $liste['prix']]);
        $this->assertSame(0, $this->getJson('/api/rapports/prix-achat?mois=2026-11')->json('total'));
        $this->assertSame(1, $this->getJson('/api/rapports/prix-achat?annee=2026&search=awa diop')->json('total'));
        $this->assertSame(0, $this->getJson('/api/rapports/prix-achat?search=inconnu')->json('total'));

        // Plus cher que le prix payé par le client : refusé, avec la raison
        $this->patchJson("/api/reservations/{$r->id}/prix-achat", ['prix_achat' => 120000])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, '120 000 XOF') && str_contains($m, 'dépasse'));
        $this->patchJson("/api/reservations/{$r->id}/prix-achat", [])->assertStatus(422);

        $this->patchJson("/api/reservations/{$r->id}/prix-achat", ['prix_achat' => 80000])->assertOk()->assertJsonPath('prix_achat', 80000)->assertJsonPath('frais', 20000);
        $r->refresh();
        $f = $this->facture($r);
        $this->assertSame([100000.0, 80000.0, 20000.0], [(float) $r->montant_total, (float) $r->montant_sous_total, (float) $r->montant_taxes]);
        $this->assertSame([100000.0, 'emis'], [(float) $f->montant_total, $f->statut], 'La facture du client garde son montant.');
        $this->assertSame(0, $this->getJson('/api/rapports/prix-achat')->json('total'));

        // Vendu à prix coûtant : confirmé, il ne revient plus dans la liste
        $autre = $this->vente('2026-12-03');
        $this->patchJson("/api/reservations/{$autre->id}/prix-achat", ['prix_achat' => 100000])->assertOk();
        $this->assertSame(0, $this->getJson('/api/rapports/prix-achat')->json('total'));

        // Ni le prix de vente, ni un agent
        $this->putJson("/api/reservations/{$r->id}", ['montant_total' => 1])->assertStatus(403);
        $this->en($this->agent, fn () => $this->patchJson("/api/reservations/{$r->id}/prix-achat", ['prix_achat' => 1])->assertStatus(403));
        $this->en($this->agent, fn () => $this->getJson('/api/rapports/prix-achat')->assertStatus(403));

        // Annulée : elle ne compte plus
        $this->en($this->owner, fn () => $this->postJson("/api/reservations/{$autre->id}/annuler", ['motif' => 'x'])->assertOk());
        $this->patchJson("/api/reservations/{$autre->id}/prix-achat", ['prix_achat' => 1])->assertStatus(422);
    }

    #[Test]
    public function with_vat_the_price_paid_by_the_client_never_moves_by_a_franc(): void
    {
        $this->a->forceFill(['tva_active' => true, 'tva_taux' => 18])->save();
        $r = $this->vente('2026-12-02', ['montant_total' => 100007]);
        foreach ([80000, 79999, 79998, 79997, 79996, 79995, 79994, 60001, 100007, 0] as $achat) {
            $this->patchJson("/api/reservations/{$r->id}/prix-achat", ['prix_achat' => $achat])->assertOk();
            $r->refresh();
            $this->assertSame(100007.0, (float) $r->montant_total, "Achat {$achat}");
            $this->assertEqualsWithDelta(100007.0, (float) $r->montant_sous_total + (float) $r->montant_taxes + (float) $r->montant_tva, 0.01, "Achat {$achat}");
            $this->assertEqualsWithDelta((float) $r->montant_taxes * 0.18, (float) $r->montant_tva, 1.2, "Achat {$achat}");
            $this->assertSame(100007.0, (float) $this->facture($r)->montant_total);
            // L'agent réenregistre la vente sans rien changer : toujours le même prix
            $ht = (float) $r->montant_sous_total + (float) $r->montant_taxes;
            $this->en($this->agent, fn () => $this->putJson("/api/reservations/{$r->id}", ['type' => 'hotel', 'montant_sous_total' => (float) $r->montant_sous_total, 'montant_taxes' => (float) $r->montant_taxes, 'montant_total' => $ht])->assertOk());
            $this->assertSame(100007.0, (float) $r->refresh()->montant_total, "Achat {$achat}, réenregistré");
        }
    }

    #[Test]
    public function each_passenger_keeps_his_price(): void
    {
        $r = $this->billet('2026-12-02', 300000, 30000, ['nombre_personnes' => 2, 'client_prix_achat' => 100000, 'client_frais' => 10000, 'passengers' => [['nom' => 'Ndiaye', 'prix_achat' => 200000, 'frais' => 20000]]]);
        $p = Participant::withoutGlobalScopes()->where('reservation_id', $r->id)->where('role', 'passenger')->orderBy('id')->get();
        $this->assertCount(2, $p);
        $this->patchJson("/api/reservations/{$r->id}/prix-achat", ['prix_achat' => 250000])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Chaque passager'));
        $par = $p->mapWithKeys(fn ($x) => [$x->nom => $x->id]);
        $this->patchJson("/api/reservations/{$r->id}/prix-achat", ['passagers' => [['id' => $par['Diop'], 'prix_achat' => 90000], ['id' => $par['Ndiaye'], 'prix_achat' => 215000]]])->assertOk()
            ->assertJsonPath('prix', 330000)->assertJsonPath('prix_achat', 305000)->assertJsonPath('frais', 25000);
        $x = Participant::withoutGlobalScopes()->whereIn('id', $par->values())->get()->mapWithKeys(fn ($q) => [$q->nom => [(float) $q->prix_achat, (float) $q->frais]]);
        $this->assertSame([[90000.0, 20000.0], [215000.0, 5000.0]], [$x['Diop'], $x['Ndiaye']]);
        // La dépense d'achat du billet suit
        $this->assertSame(305000.0, (float) Depense::withoutGlobalScopes()->where('reservation_id', $r->id)->where('source', 'reservation')->value('montant'));
    }

    #[Test]
    public function a_visa_price_is_given_for_one_applicant(): void
    {
        $id = $this->en($this->agent, fn () => $this->postJson('/api/demandes-visa', ['client_id' => $this->c->id, 'pays_destination' => 'France', 'frais_consulaires' => 60000, 'frais_service' => 0,
            'demandeurs' => [['nom' => 'Diop', 'prenom' => 'Awa'], ['nom' => 'Fall', 'prenom' => 'Moussa']]])->assertCreated()->json('id'));
        $this->getJson('/api/rapports/prix-achat')->assertJsonPath('total', 1)->assertJsonPath('data.0.kind', 'visa')->assertJsonPath('data.0.nombre', 2);
        $this->patchJson("/api/demandes-visa/{$id}/prix-achat", ['prix_achat' => 70000])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'chaque demandeur'));
        $this->patchJson("/api/demandes-visa/{$id}/prix-achat", ['prix_achat' => 45000])->assertOk()->assertJsonPath('prix', 120000)->assertJsonPath('frais', 30000);
        $v = DemandeVisa::withoutGlobalScopes()->find($id);
        $this->assertSame([45000.0, 15000.0, 120000.0], [$v->frais_consulaires, $v->frais_service, $v->montant_total]);
        $this->assertSame(120000.0, (float) $v->factures()->withoutGlobalScopes()->value('montant_total'));
        $this->assertSame(0, $this->getJson('/api/rapports/prix-achat')->json('total'));
    }

    // ── Clôture ──────────────────────────────────────────────────────────────

    #[Test]
    public function a_closed_month_no_longer_changes_until_a_manager_reopens_it(): void
    {
        $r = $this->vente('2026-11-10');
        $f = $this->facture($r);
        $p = $this->postJson("/api/factures/{$f->id}/paiements", ['montant' => 40000, 'mode_paiement' => 'especes', 'date_paiement' => '2026-11-12'])->assertCreated()->json('paiement.id');
        $d = $this->depense('2026-11-15', 'bureau', 25000, ['statut' => 'en_attente']);

        // Mois en cours : pas encore
        $this->postJson('/api/clotures', ['mois' => '2026-12'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, '01/01/2027'));
        $this->en($this->agent, fn () => $this->postJson('/api/clotures', ['mois' => '2026-11'])->assertStatus(403));
        $this->getJson('/api/clotures/2026-11')->assertOk()->assertJsonPath('sans_prix_achat', 1)->assertJsonPath('sans_facture', 0)->assertJsonPath('depenses_a_regler.nombre', 1);
        $this->postJson('/api/clotures', ['mois' => '2026-11'])->assertCreated()->assertJsonPath('mois', ['2026-11']);
        $this->postJson('/api/clotures', ['mois' => '2026-11'])->assertStatus(422);

        $clos = fn ($reponse) => $reponse->assertStatus(422)->assertJsonPath('code', 'mois_clos')->assertJsonPath('message', fn ($m) => str_starts_with($m, 'Le mois de novembre 2026 est clôturé'));
        // Ventes
        $clos($this->patchJson("/api/reservations/{$r->id}/prix-achat", ['prix_achat' => 80000]));
        $this->en($this->owner, function () use ($clos, $r) {
            $clos($this->putJson("/api/reservations/{$r->id}", ['type' => 'hotel', 'montant_total' => 120000, 'montant_sous_total' => 120000]));
            $clos($this->postJson("/api/reservations/{$r->id}/annuler", ['motif' => 'x', 'retour' => 'avoir']))->assertJsonPath('message', fn ($m) => str_contains($m, 'rouvrez ce mois'));
        });
        // Paiements
        $clos($this->postJson("/api/paiements/{$p}/annuler", ['motif' => 'Erreur']))->assertJsonPath('message', fn ($m) => str_contains($m, 'Demandez à un responsable'));
        $clos($this->putJson("/api/paiements/{$p}", ['montant' => 30000]));
        $clos($this->putJson("/api/paiements/{$p}", ['date_paiement' => '2026-12-01']));
        $clos($this->postJson("/api/factures/{$f->id}/paiements", ['montant' => 1000, 'mode_paiement' => 'wave', 'date_paiement' => '2026-11-30']));
        // Dépenses
        $clos($this->postJson('/api/depenses', ['date_depense' => '2026-11-20', 'categorie' => 'bureau', 'libelle' => 'X', 'montant' => 1]));
        $clos($this->putJson("/api/depenses/{$d}", ['montant' => 1]));
        $clos($this->deleteJson("/api/depenses/{$d}"));
        $clos($this->putJson('/api/depenses/' . $this->depense('2026-12-02', 'bureau', 500), ['date_depense' => '2026-11-02']));
        $this->assertSame([100000.0, 'confirmee'], [(float) $r->refresh()->montant_total, $r->statut]);
        $this->assertSame([40000.0, 'recu'], [(float) Paiement::withoutGlobalScopes()->find($p)->montant, Paiement::withoutGlobalScopes()->find($p)->statut]);

        // Ce qui ne compte pas, et ce qui arrive aujourd'hui, restent possibles
        $this->en($this->agent, fn () => $this->putJson("/api/reservations/{$r->id}", ['type' => 'hotel', 'notes' => 'Arrivée tardive'])->assertOk());
        $this->putJson("/api/depenses/{$d}", ['statut' => 'paye', 'mode_paiement' => 'cash'])->assertOk();
        $this->postJson("/api/factures/{$f->id}/paiements", ['montant' => 60000, 'mode_paiement' => 'wave'])->assertCreated();
        $this->assertSame('paye_totalement', $f->refresh()->statut);

        // Seul un responsable rouvre, avec un motif
        $this->postJson('/api/clotures/2026-11/rouvrir', ['motif' => 'Prix faux'])->assertStatus(403)->assertJsonPath('message', fn ($m) => str_contains($m, 'responsable'));
        $this->en($this->owner, function () use ($r) {
            $this->postJson('/api/clotures/2026-11/rouvrir', [])->assertStatus(422);
            $this->postJson('/api/clotures/2026-11/rouvrir', ['motif' => 'Prix faux'])->assertOk();
            $this->putJson("/api/reservations/{$r->id}", ['type' => 'hotel', 'montant_total' => 120000, 'montant_sous_total' => 120000])->assertOk();
        });
        $m = collect($this->getJson('/api/rapports/compte-resultat?annee=2026')->json('mois'))->firstWhere('mois', '2026-11');
        $this->assertNull($m['cloture']);
        $this->assertSame('Prix faux', $m['rouvert']['motif']);
        $this->postJson('/api/clotures', ['mois' => '2026-11'])->assertCreated();
        $this->assertSame(2, ClotureMois::withoutGlobalScopes()->where('agency_id', $this->a->id)->count());
    }

    #[Test]
    public function what_starts_counting_today_takes_todays_date(): void
    {
        $r = $this->vente('2026-11-10', ['statut' => 'en_attente']);
        $vendu = $this->vente('2026-11-11');
        $cheque = $this->postJson('/api/factures/' . $this->facture($vendu)->id . '/paiements', ['montant' => 5000, 'mode_paiement' => 'cheque', 'statut' => 'en_attente', 'date_paiement' => '2026-11-12'])->assertCreated()->json('paiement.id');
        $r->refresh();
        if ($r->statut !== 'en_attente') {
            Reservation::withoutEvents(fn () => $r->forceFill(['statut' => 'en_attente'])->save());
        }
        $this->postJson('/api/clotures', ['mois' => '2026-11'])->assertCreated();

        $this->en($this->agent, fn () => $this->postJson("/api/reservations/{$r->id}/confirmer")->assertOk());
        $this->assertSame(['confirmee', '2026-12-15'], [$r->refresh()->statut, $r->created_at->toDateString()]);
        $this->putJson("/api/paiements/{$cheque}", ['statut' => 'recu'])->assertOk();
        $this->assertSame('2026-12-15', Carbon::parse(Paiement::withoutGlobalScopes()->find($cheque)->date_paiement)->toDateString());
    }

    #[Test]
    public function an_expense_linked_to_a_closed_sale_passes_only_when_its_cost_stays_the_same(): void
    {
        $r = $this->vente('2026-11-10');
        $this->patchJson("/api/reservations/{$r->id}/prix-achat", ['prix_achat' => 80000])->assertOk();
        $this->postJson('/api/clotures', ['mois' => '2026-11'])->assertCreated();
        // La facture de l'hôtel arrive en décembre, au prix déjà connu
        $d = $this->depense('2026-12-05', 'hotel_externe', 80000, ['reservation_id' => $r->id]);
        $this->postJson('/api/depenses', ['date_depense' => '2026-12-05', 'categorie' => 'hotel_externe', 'libelle' => 'Hôtel', 'montant' => 90000, 'reservation_id' => $r->id])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, $r->reference));
        $this->deleteJson("/api/depenses/{$d}")->assertOk();
        $c = CompteResultatChiffres::du($this->a, 2026);
        $this->assertSame([80000.0, 0.0], [$c['2026-11']['total_achats'], (float) $c['2026-12']['total_achats']]);
    }

    #[Test]
    public function closing_can_include_the_months_before_and_stays_in_its_agency(): void
    {
        $this->vente('2026-09-10');
        $this->vente('2026-11-10');
        [$b, $patronB, , , $clientB] = $this->agence();
        $this->getJson('/api/clotures/2026-11')->assertJsonPath('ouverts_avant', ['2026-09', '2026-10']);
        $this->postJson('/api/clotures', ['mois' => '2026-11', 'avec_precedents' => true])->assertCreated()->assertJsonPath('mois', ['2026-09', '2026-10', '2026-11']);
        // L'autre agence n'est pas concernée
        $this->en($patronB, function () {
            $this->postJson('/api/depenses', ['date_depense' => '2026-11-20', 'categorie' => 'bureau', 'libelle' => 'X', 'montant' => 1])->assertCreated();
            $this->postJson('/api/clotures/2026-11/rouvrir', ['motif' => 'Essai'])->assertStatus(422);
        });
        // Un fichier Excel ne rouvre pas un mois clôturé
        Tenant::set($this->a->id, false);
        $ligne = ['ligne' => 2, 'date' => '2026-11-20', 'payeur' => 'Moussa Fall', 'benef' => 'Moussa Fall', 'itin' => 'DKR-CDG', 'pnr' => 'QWERTY', 'achat' => 90000.0, 'frais' => 10000.0, 'total' => 100000.0, 'assurance' => false];
        $bilan = (new ImportVentes())->importer([$ligne, ['ligne' => 3, 'date' => '2026-12-03', 'pnr' => 'ASDFGH'] + $ligne], $this->a->id, 'Essai', true);
        $this->assertSame([1, 1], [$bilan['nouvelles'], count($bilan['a_verifier'])]);
        $this->assertStringContainsString('novembre 2026 est clôturé', $bilan['a_verifier'][0]['raison']);
    }

    // ── Compte de résultat ───────────────────────────────────────────────────

    #[Test]
    public function the_income_statement_adds_up_by_month_and_by_year(): void
    {
        $this->billet('2026-10-05', 200000, 25000);
        $hotel = $this->vente('2026-10-08');                                   // sans prix d'achat : aucun bénéfice inventé
        $relie = $this->vente('2026-11-03', ['montant_total' => 150000]);      // coût donné par la dépense reliée
        $this->depense('2026-11-04', 'hotel_externe', 110000, ['reservation_id' => $relie->id]);
        $this->depense('2026-11-04', 'transport', 5000, ['reservation_id' => $relie->id]);
        $annulee = $this->vente('2026-11-05');
        $this->en($this->owner, fn () => $this->postJson("/api/reservations/{$annulee->id}/annuler", ['motif' => 'x', 'penalite' => 12000])->assertOk());
        $this->depense('2026-10-31', 'salaires', 60000, ['statut' => 'en_attente']);
        $this->depense('2026-11-30', 'bureau', 15000);
        $this->depense('2026-11-30', 'billet_externe', 7000);
        $this->depense('2025-12-31', 'bureau', 999);

        $j = $this->getJson('/api/rapports/compte-resultat?annee=2026')->assertOk()->json();
        $m = collect($j['mois'])->keyBy('mois');
        $attendu = fn ($x) => array_map('intval', [$x['ventes'], $x['achats'], $x['marge'], $x['charges'], $x['resultat']]);
        $this->assertSame([325000, 300000, 25000, 60000, -35000], $attendu($m['2026-10']));
        $this->assertSame([162000, 122000, 40000, 15000, 25000], $attendu($m['2026-11']));
        $this->assertSame([487000, 422000, 65000, 75000, -10000], $attendu($j['total']));
        $this->assertSame([1, 1, 12], [$j['total']['sans_prix_achat'], $j['total']['achats_sans_vente'], count($j['mois'])]);
        $this->assertSame([2026, 2025], $j['annees']);
        $l = collect($j['lignes'])->keyBy('cle');
        $this->assertSame([12000, 7000], [(int) $l['ventes.penalites']['valeurs'][10], (int) $l['achats.sans_vente']['valeurs'][12]]);
        $this->assertArrayNotHasKey('ventes.tva', $l->all());
        // Même chiffre d'affaires que la page Paiements, hors pénalités
        $this->assertSame(475000, (int) $this->getJson('/api/rapports/chiffre-affaires?annee=2026')->json('total.chiffre'));

        // Prix d'achat complété : la marge apparaît
        $this->patchJson("/api/reservations/{$hotel->id}/prix-achat", ['prix_achat' => 70000])->assertOk();
        $this->assertSame(95000, (int) $this->getJson('/api/rapports/compte-resultat?annee=2026')->json('total.marge'));

        // Excel : ses formules donnent les mêmes totaux
        foreach (['annee=2026' => 'N', 'mois=2026-10' => 'C'] as $q => $col) {
            $xlsx = tempnam(sys_get_temp_dir(), 'cr') . '.xlsx';
            file_put_contents($xlsx, $this->get("/api/rapports/compte-resultat/excel?{$q}")->assertOk()->streamedContent());
            $sh = IOFactory::load($xlsx)->getActiveSheet();
            $rangs = [];
            foreach (range(6, 40) as $i) { $rangs[(string) $sh->getCell("A{$i}")->getValue()] = $i; }
            $val = fn ($label) => (int) round((float) $sh->getCell($col . $rangs[$label])->getCalculatedValue());
            $this->assertSame($q === 'annee=2026' ? [487000, 392000, 95000, 75000, 20000] : [325000, 270000, 55000, 60000, -5000],
                [$val('Total des ventes'), $val('Total des achats'), $val('Marge'), $val('Total des charges'), $val('Résultat')], $q);
            unlink($xlsx);
            $pdf = $this->get("/api/rapports/compte-resultat/pdf?{$q}")->assertOk();
            $this->assertStringStartsWith('%PDF', $pdf->getContent());
        }
        $this->getJson('/api/rapports/compte-resultat/pdf?mois=2027-02')->assertStatus(422);
        $this->en($this->agent, fn () => $this->getJson('/api/rapports/compte-resultat')->assertStatus(403));
    }

    #[Test]
    public function vat_is_left_out_of_the_profit(): void
    {
        $this->a->forceFill(['tva_active' => true, 'tva_taux' => 18])->save();
        $this->billet('2026-11-05', 200000, 50000);
        $c = CompteResultatChiffres::du($this->a, 2026)['2026-11'];
        $this->assertSame([-9000.0, 250000.0, 200000.0, 50000.0, 0.0], [$c['ventes']['tva'], $c['total_ventes'], $c['total_achats'], $c['marge'], $c['total_charges']]);
    }
}

/** Chiffres d'une agence, sans passer par l'API. */
final class CompteResultatChiffres
{
    public static function du(Agency $a, int $annee): array
    {
        Tenant::set($a->id, false);
        try {
            return CompteResultat::parMois($annee);
        } finally {
            Tenant::reset();
        }
    }
}
