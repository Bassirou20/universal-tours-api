<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\Notification;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Models\User;
use App\Services\ImportVentes;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Reprise des ventes importées : tri payée / due / en partie, et import sans double. */
class TriImportTest extends TestCase
{
    private Agency $a;
    private User $owner;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $this->a = Agency::create(['name' => 'Tri', 'slug' => 'tri-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        [$this->owner, $this->agent] = array_map(fn ($r) => User::create(['agency_id' => $this->a->id, 'nom' => $r, 'prenom' => 'T', 'role' => $r, 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password')]), ['owner', 'agent']);
        Tenant::set($this->a->id, false);
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function vente(float $prix, string $date = '2026-02-10'): Reservation
    {
        Tenant::set($this->a->id, false);
        $c = Client::first() ?? Client::create(['agency_id' => $this->a->id, 'nom' => 'Diop', 'prenom' => 'Awa']);
        $r = new Reservation();
        $r->timestamps = false;
        $r->forceFill(['agency_id' => $this->a->id, 'client_id' => $c->id, 'type' => 'billet_avion', 'statut' => 'confirmee', 'reference' => 'T-' . Str::random(8), 'montant_total' => $prix,
            'notes' => 'Import Excel', 'import_paiement' => 'Espèces 400 000', 'created_at' => $date, 'updated_at' => $date])->saveQuietly();

        return $r;
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function sorting_creates_dated_invoices_and_payments_and_can_be_undone(): void
    {
        [$p, $d, $m, $z] = [$this->vente(100000), $this->vente(50000), $this->vente(80000, '2026-03-05'), $this->vente(30000)];
        $n = Notification::withoutGlobalScopes()->where('agency_id', $this->a->id)->count();
        $l = $this->getJson('/api/factures/a-trier')->assertOk()->json();
        $this->assertSame([4, 'Espèces 400 000', 'Awa Diop'], [$l['total'], $l['groupes'][0]['lignes'][0]['indication'], $l['groupes'][0]['client']['nom']]);
        $this->assertEquals(260000, $l['montant']);

        $corps = ['mode_paiement' => 'wave', 'lignes' => [['id' => $p->id, 'etat' => 'payee'], ['id' => $d->id, 'etat' => 'due'], ['id' => $m->id, 'etat' => 'partielle', 'montant' => 30000], ['id' => $z->id, 'etat' => 'partielle', 'montant' => 30000]]];
        $this->actingAs($this->agent, 'sanctum');
        $this->postJson('/api/factures/trier', $corps)->assertStatus(403);
        $this->actingAs($this->owner, 'sanctum');
        $r = $this->postJson('/api/factures/trier', $corps)->assertOk()->json();
        $this->assertSame([3, 1, $z->id], [count($r['faites']), count($r['refusees']), $r['refusees'][0]['id']]);
        $f = fn ($x) => Facture::withoutGlobalScopes()->where('reservation_id', $x->id)->first();
        $this->assertSame(['paye_totalement', 'emis', 'paye_partiellement'], [$f($p)->statut, $f($d)->statut, $f($m)->statut]);
        $this->assertSame('2026-03-05', $f($m)->date_facture->toDateString());
        $pa = Paiement::withoutGlobalScopes()->where('facture_id', $f($p)->id)->first();
        $this->assertSame(['2026-02-10', 'wave', 100000.0], [$pa->date_paiement->toDateString(), $pa->mode_paiement, (float) $pa->montant]);
        $this->assertNull($f($z));
        $this->assertSame($n, Notification::withoutGlobalScopes()->where('agency_id', $this->a->id)->count(), 'Aucune rafale de notifications.');
        $this->assertEquals(0, $this->getJson('/api/dashboard')->json('kpis.encaisse_mois'), 'L\'encaissé du mois ne bouge pas.');
        $this->assertEquals(100000, $this->getJson('/api/dashboard')->json('kpis.reste_a_encaisser'));
        // Deux fois le même tri : refusé
        $this->assertCount(4, $this->postJson('/api/factures/trier', $corps)->json('refusees'));

        $this->postJson('/api/factures/trier/defaire', ['factures' => array_column($r['faites'], 'facture_id')])->assertOk()->assertJsonPath('defaites', 3);
        $this->assertSame(4, $this->getJson('/api/factures/a-trier')->json('total'));
        $this->assertEquals(0, $this->getJson('/api/dashboard')->json('kpis.reste_a_encaisser'));
        // Un paiement normal ne se défait pas par là
        $this->postJson('/api/factures/trier', ['mode_paiement' => 'wave', 'lignes' => [['id' => $d->id, 'etat' => 'due']]])->assertOk();
        $fd = Facture::withoutGlobalScopes()->where('reservation_id', $d->id)->where('statut', '!=', 'annule')->first();
        $this->postJson("/api/factures/{$fd->id}/paiements", ['montant' => 1000, 'mode_paiement' => 'especes'])->assertCreated();
        $this->postJson('/api/factures/trier/defaire', ['factures' => [$fd->id]])->assertJsonPath('defaites', 0);
    }

    private function l(array $o = []): array
    {
        return $o + ['ligne' => 1, 'date' => '2026-02-03', 'payeur' => 'SOLENER', 'benef' => 'FAYE SALIOU', 'itin' => 'DSS-NKC-DSS', 'pnr' => 'XS5R4O', 'achat' => 277100.0, 'frais' => 73900.0, 'total' => 351000.0, 'assurance' => false, 'indication' => null];
    }

    private function importer(array $lignes): array
    {
        Tenant::set($this->a->id, false);

        return (new ImportVentes())->importer($lignes, $this->a->id, 'f.xlsx', true);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function importing_again_or_a_corrected_file_never_doubles_a_sale(): void
    {
        $fichier = [$this->l(), $this->l(['benef' => 'LY EL HADJ']), $this->l(['pnr' => '', 'assurance' => true, 'total' => 18500.0, 'achat' => 15743.0, 'frais' => 2757.0, 'itin' => 'ASSURANCE']),
            $this->l(['pnr' => 'XSHFFB', 'total' => 413600.0]), $this->l(['pnr' => 'XSHFFB', 'total' => 96500.0]), $this->l(['pnr' => 'PETIT', 'total' => 351.0]), $this->l(['pnr' => 'VIDE', 'total' => null])];
        $b = $this->importer($fichier);
        $this->assertSame([5, 0, 2], [$b['nouvelles'], $b['connues'], count($b['a_verifier'])]);
        $this->assertSame(5, Reservation::count());
        $this->assertSame(1, Client::count(), 'Un seul client.');
        $this->assertSame(0, Facture::count(), 'Rien n\'est dû avant le tri.');
        $this->assertSame(5, $this->getJson('/api/factures/a-trier')->json('total'));

        // Même fichier, puis version corrigée (montant, ordre du nom, casse)
        $this->assertSame([0, 5, 0], array_values(array_intersect_key($this->importer($fichier), array_flip(['nouvelles', 'connues', 'corrigees']))));
        $fichier[0] = $this->l(['benef' => 'Saliou Faye', 'total' => 360000.0, 'frais' => 82900.0]);
        $b = $this->importer($fichier);
        $this->assertSame([0, 5, 1], [$b['nouvelles'], $b['connues'], $b['corrigees']]);
        $this->assertSame(5, Reservation::count());
        $this->assertSame(1, Reservation::where('montant_total', 360000)->count());

        // Une vente supprimée n'est pas recréée ; une vente payée ne descend pas sous le payé
        $x = Reservation::where('montant_total', 360000)->first();
        $this->postJson('/api/factures/trier', ['mode_paiement' => 'wave', 'lignes' => [['id' => $x->id, 'etat' => 'payee']]])->assertOk();
        $fichier[0] = $this->l(['total' => 100000.0]);
        $b = $this->importer($fichier);
        $this->assertSame(360000.0, (float) $x->fresh()->montant_total);
        $this->assertCount(3, $b['a_verifier']);
        Reservation::where('montant_total', 96500)->first()->delete();
        $b = $this->importer($fichier);
        $this->assertSame([0, 1], [$b['nouvelles'], $b['supprimees']]);

        // Une autre agence importe les mêmes ventes pour elle
        $autre = Agency::create(['name' => 'B', 'slug' => 'b-' . Str::lower(Str::random(8)), 'ref_prefix' => Str::upper(Str::random(3)), 'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        Tenant::set($autre->id, false);
        $this->assertSame(5, (new ImportVentes())->importer($fichier, $autre->id, 'f.xlsx', true)['nouvelles']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function amounts_and_dates_are_read_as_written(): void
    {
        foreach (['497,000' => 497000.0, '1,005,600' => 1005600.0, '1.005.600' => 1005600.0, '12 500' => 12500.0, '-97,700' => -97700.0, '351,5' => 351.5, '' => null, 'O.M' => null] as $s => $v) {
            $this->assertSame($v, ImportVentes::montant((string) $s), (string) $s);
        }
        $this->assertSame(497000.0, ImportVentes::montant(497000));
        $this->assertSame(['2026-02-03', '2026-03-29', '2026-02-03', null, null], [ImportVentes::date('3/2', 2026), ImportVentes::date('29/3/26', 2025), ImportVentes::date(46056, 2026), ImportVentes::date('31/2', 2026), ImportVentes::date('bof', 2026)]);
    }
}
