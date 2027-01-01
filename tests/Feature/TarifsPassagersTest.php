<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Depense;
use App\Models\Facture;
use App\Models\Participant;
use App\Models\Reservation;
use App\Models\User;
use App\Services\VentesDuMois;
use App\Support\LignesFacturePdf;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** 2026-12-29 : sur un billet à plusieurs, chaque passager a son prix d'achat et ses frais. */
class TarifsPassagersTest extends TestCase
{
    private Agency $a;
    private User $agent;
    private Client $c;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $this->a = Agency::create(['name' => 'Tarifs ' . Str::random(4), 'slug' => 'tarifs-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'phone' => '338000000',
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $this->agent = User::create(['agency_id' => $this->a->id, 'nom' => 'agent', 'prenom' => 'T', 'role' => 'agent', 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password')]);
        Tenant::set($this->a->id, false);
        $this->c = Client::create(['nom' => 'Diop', 'prenom' => 'Awa', 'telephone' => '+221 77 000 00 11']);
        Tenant::reset();
        $this->actingAs($this->agent, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    /** Une mère (300 000 + 15 000), un enfant (225 000 + 10 000), un bébé (30 000, sans frais) : 580 000. */
    private function corps(array $o = []): array
    {
        return $o + [
            'type' => 'billet_avion', 'client_id' => $this->c->id, 'nombre_personnes' => 3,
            // Montants envoyés faux exprès : le serveur refait la somme
            'montant_sous_total' => 1, 'montant_taxes' => 1, 'montant_total' => 2,
            'flight_details' => ['ville_depart' => 'Dakar', 'ville_arrivee' => 'Paris'],
            'passenger_is_client' => true, 'client_pnr' => 'AAA111', 'client_prix_achat' => 300000, 'client_frais' => 15000,
            'passengers' => [
                ['nom' => 'Diop', 'prenom' => 'Moussa', 'pnr' => 'BBB222', 'prix_achat' => 225000, 'frais' => 10000],
                ['nom' => 'Diop', 'prenom' => 'Bébé', 'pnr' => 'AAA111', 'prix_achat' => 30000],
            ],
        ];
    }

    private function montants(int $id): array
    {
        $r = Reservation::withoutGlobalScopes()->find($id);

        return [(float) $r->montant_sous_total, (float) $r->montant_taxes, (float) $r->montant_tva, (float) $r->montant_total];
    }

    private function facture(int $id): Facture
    {
        return Facture::withoutGlobalScopes()->with(['reservation.participants', 'reservation.flightDetails'])->where('reservation_id', $id)->firstOrFail();
    }

    private function lignes(Facture $f): array
    {
        return LignesFacturePdf::construire($f, null, (float) $f->montant_total - (float) $f->montant_tva, (float) $f->montant_tva);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_sale_is_the_sum_of_each_passenger_fare(): void
    {
        $id = $this->postJson('/api/reservations', $this->corps())->assertCreated()->json('id');
        $this->assertSame([555000.0, 25000.0, 0.0, 580000.0], $this->montants($id));
        $tarifs = Participant::withoutGlobalScopes()->where('reservation_id', $id)->orderBy('id')->get()->map(fn ($p) => [$p->prenom, (float) $p->prix_achat, (float) $p->frais])->all();
        $this->assertSame([['Awa', 300000.0, 15000.0], ['Moussa', 225000.0, 10000.0], ['Bébé', 30000.0, 0.0]], $tarifs);
        $this->assertSame(580000.0, (float) $this->facture($id)->montant_total);
        // La dépense d'achat et la marge du mois suivent la somme
        $this->assertSame(555000.0, (float) Depense::withoutGlobalScopes()->where('reservation_id', $id)->sum('montant'));
        Tenant::set($this->a->id, false);
        $l = VentesDuMois::lignes(now()->startOfMonth(), now()->endOfMonth())->first();
        Tenant::reset();
        $this->assertSame([555000.0, 25000.0, 580000.0], [$l['achat'], $l['frais'], $l['total']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_invoice_gives_each_price_but_never_the_cost_or_the_fees(): void
    {
        $id = $this->postJson('/api/reservations', $this->corps())->assertCreated()->json('id');
        $lignes = $this->lignes($this->facture($id));
        $this->assertSame([null, 315000.0, 235000.0, 30000.0], array_column($lignes, 'montant'));
        $this->assertSame(['- Awa DIOP, PNR AAA111', '- Moussa DIOP, PNR BBB222', '- Bébé DIOP, PNR AAA111'], array_slice(array_column($lignes, 'texte'), 1));

        $f = $this->facture($id);
        $pdf = html_entity_decode(strip_tags(view('pdf.facture', ['facture' => $f, 'logoPath' => null, 'agency' => $this->a,
            'pay' => ['paid' => 0, 'remaining' => 580000, 'percent' => 0]])->render()));
        $r = Reservation::withoutGlobalScopes()->with(['client', 'participants', 'flightDetails', 'factures.paiements'])->find($id);
        $devis = html_entity_decode(strip_tags(view('devis', ['reservation' => $r, 'devis' => ['numero' => 'D', 'date' => now(), 'validite' => now()], 'montant_total' => 580000,
            'prixPassagers' => \App\Support\TarifsPassagers::prix($r), 'pay' => ['label' => '', 'paid' => 0, 'remaining' => 580000, 'percent' => 0], 'logoPath' => null, 'agency' => $this->a])->render()));
        foreach ([$pdf, $devis] as $texte) {
            $texte = preg_replace('/[\s\x{00a0}\x{202f}]+/u', ' ', $texte);
            foreach (['315 000', '235 000', '30 000', '580 000'] as $vu) {
                $this->assertStringContainsString($vu, $texte);
            }
            foreach (['300 000', '225 000', '15 000 ', '10 000', '555 000', '25 000'] as $interne) {
                $this->assertDoesNotMatchRegularExpression('/(?<!\d)(?<!\d )' . preg_quote(trim($interne)) . '(?! ?\d)/', $texte);
            }
        }
        $this->assertSame('application/pdf', $this->get("/api/reservations/{$id}/devis-pdf")->assertOk()->headers->get('content-type'));
        $this->assertSame('application/pdf', $this->get("/api/factures/{$f->id}/pdf")->assertOk()->headers->get('content-type'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_change_follows_and_one_price_for_all_still_works(): void
    {
        $id = $this->postJson('/api/reservations', $this->corps())->assertCreated()->json('id');
        $gens = fn (array $prix) => array_map(fn ($n, $p) => ['nom' => $n] + ($p ? ['prix_achat' => $p[0], 'frais' => $p[1]] : []), ['A', 'B'], $prix);
        $this->putJson("/api/reservations/{$id}", ['type' => 'billet_avion', 'nombre_personnes' => 2, 'montant_total' => 5, 'passengers' => $gens([[100000, 5000], [80000, 0]])])->assertOk();
        $this->assertSame([180000.0, 5000.0, 0.0, 185000.0], $this->montants($id));
        $this->assertSame(185000.0, (float) $this->facture($id)->montant_total);

        // Un tarif sur deux : refusé, rien ne change
        $this->putJson("/api/reservations/{$id}", ['type' => 'billet_avion', 'nombre_personnes' => 2, 'passengers' => $gens([[100000, 5000], null])])
            ->assertStatus(422)->assertJsonValidationErrors(['passengers']);
        $this->postJson('/api/reservations', $this->corps(['client_prix_achat' => null]))->assertStatus(422)->assertJsonValidationErrors(['passengers']);
        $this->assertSame([180000.0, 5000.0, 0.0, 185000.0], $this->montants($id));

        // Un seul prix pour tous : les montants envoyés comptent, comme avant
        $this->putJson("/api/reservations/{$id}", ['type' => 'billet_avion', 'nombre_personnes' => 2, 'montant_sous_total' => 200000, 'montant_taxes' => 11000, 'montant_total' => 211000,
            'passengers' => $gens([null, null])])->assertOk();
        $this->assertSame([200000.0, 11000.0, 0.0, 211000.0], $this->montants($id));
        $this->assertSame([null, null], Participant::withoutGlobalScopes()->whereNull('deleted_at')->where('reservation_id', $id)->pluck('prix_achat')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function an_already_recorded_and_paid_ticket_can_get_one_fare_per_passenger(): void
    {
        // Ancien billet : un seul prix pour deux passagers, entièrement payé
        $id = $this->postJson('/api/reservations', ['type' => 'billet_avion', 'client_id' => $this->c->id, 'nombre_personnes' => 2,
            'montant_sous_total' => 400000, 'montant_taxes' => 20000, 'montant_total' => 420000, 'flight_details' => ['ville_depart' => 'Dakar', 'ville_arrivee' => 'Tunis'],
            'passenger_is_client' => true, 'client_pnr' => 'AAA111', 'passengers' => [['nom' => 'Sy', 'pnr' => 'BBB222']]])->assertCreated()->json('id');
        $this->postJson("/api/factures/{$this->facture($id)->id}/paiements", ['montant' => 420000, 'mode_paiement' => 'especes'])->assertSuccessful();
        $this->assertSame('paye_totalement', $this->facture($id)->statut);
        $gens = fn (array $a, array $b) => ['type' => 'billet_avion', 'nombre_personnes' => 2, 'passengers' => [
            ['nom' => 'Diop', 'prenom' => 'Awa', 'pnr' => 'AAA111', 'prix_achat' => $a[0], 'frais' => $a[1]], ['nom' => 'Sy', 'pnr' => 'BBB222', 'prix_achat' => $b[0], 'frais' => $b[1]]]];
        $tarifs = fn () => Participant::withoutGlobalScopes()->whereNull('deleted_at')->where('reservation_id', $id)->orderBy('id')->get()->map(fn ($p) => [$p->nom, $p->pnr, $p->prix_achat])->all();

        // Même total, réparti : la facture reste soldée et donne le prix de chacun
        $this->putJson("/api/reservations/{$id}", $gens([250000, 12000], [150000, 8000]))->assertOk();
        $f = $this->facture($id);
        $this->assertSame(['paye_totalement', 420000.0], [$f->statut, (float) $f->montant_total]);
        $this->assertSame([null, 262000.0, 158000.0], array_column($this->lignes($f), 'montant'));

        // Sous ce qui est déjà payé : refusé, et les passagers gardent leurs tarifs
        $avant = $tarifs();
        $this->putJson("/api/reservations/{$id}", $gens([100000, 0], [100000, 0]))->assertStatus(422);
        $this->assertSame($avant, $tarifs());

        // Un tarif corrigé à la hausse : la facture suit, et le reste à payer apparaît
        $this->putJson("/api/reservations/{$id}", $gens([260000, 12000], [150000, 8000]))->assertOk();
        $f = $this->facture($id);
        $this->assertSame(['paye_partiellement', 430000.0], [$f->statut, (float) $f->montant_total]);
        $this->assertSame([['Diop', 'AAA111', '260000.00'], ['Sy', 'BBB222', '150000.00']], $tarifs());
        $this->assertSame(410000.0, (float) Depense::withoutGlobalScopes()->where('reservation_id', $id)->sum('montant'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function fares_that_no_longer_match_the_sale_are_not_printed(): void
    {
        $id = $this->postJson('/api/reservations', $this->corps())->assertCreated()->json('id');
        // Prix de la vente changé ailleurs, sans toucher aux passagers
        $this->putJson("/api/reservations/{$id}", ['montant_sous_total' => 555000, 'montant_taxes' => 45000, 'montant_total' => 600000])->assertOk();
        $montants = array_column($this->lignes($this->facture($id)), 'montant');
        $this->assertNotContains(315000.0, $montants);
        $this->assertSame(600000.0, (float) array_sum($montants));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function vat_applies_to_the_sum_of_the_fees(): void
    {
        $this->a->update(['tva_active' => true, 'tva_taux' => 18]);
        $id = $this->postJson('/api/reservations', $this->corps())->assertCreated()->json('id');
        $m = $this->montants($id);
        if ($m[2] <= 0) {
            $this->fail('La TVA de l\'agence n\'est pas appliquée : vérifier les réglages du test.');
        }
        $this->assertSame([555000.0, 25000.0, 4500.0, 584500.0], $m);
        $lignes = $this->lignes($this->facture($id));
        $this->assertSame([null, 315000.0, 235000.0, 30000.0], array_column($lignes, 'montant'), 'Prix hors TVA par passager.');
        $this->assertSame(4500.0, $lignes[0]['tva']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_grouped_invoice_lists_each_passenger_price(): void
    {
        $x = $this->postJson('/api/reservations', $this->corps())->assertCreated()->json('id');
        $y = $this->postJson('/api/reservations', $this->corps(['nombre_personnes' => 2, 'passengers' => [['nom' => 'Seck']], 'client_prix_achat' => null, 'client_frais' => null,
            'montant_sous_total' => 90000, 'montant_taxes' => 10000, 'montant_total' => 100000]))->assertCreated()->json('id');
        Tenant::set($this->a->id, false);
        $g = Facture::create(['numero' => 'GRP-' . Str::random(6), 'date_facture' => now(), 'montant_total' => 680000, 'statut' => 'emis']);
        Facture::whereIn('reservation_id', [$x, $y])->update(['groupe_id' => $g->id]);
        $lignes = \App\Services\FactureDossier::lignes($g);
        Tenant::reset();
        $this->assertSame([315000.0, 235000.0, 30000.0], array_column($lignes[0]['passagers'], 'prix'));
        $this->assertSame([], $lignes[1]['passagers']);
        $this->assertStringNotContainsString('300000', json_encode($lignes));
        $texte = LignesFacturePdf::construire($g, $lignes, 680000, 0);
        $this->assertSame(680000.0, (float) array_sum(array_column($texte, 'montant')));
    }
}
