<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\DemandeVisa;
use App\Models\Facture;
use App\Models\Reservation;
use App\Models\User;
use App\Services\ImportVentes;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** Import de réservations depuis le modèle Excel, depuis l'écran. */
class ImportReservationsExcelTest extends TestCase
{
    private Agency $a;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $this->a = Agency::create(['name' => 'Imp', 'slug' => 'imp-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $this->owner = User::create(['agency_id' => $this->a->id, 'nom' => 'O', 'prenom' => 'T', 'role' => User::ROLE_OWNER, 'actif' => true, 'email' => 'imp-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        Tenant::set($this->a->id, false);
        // Client déjà connu, retrouvé par son téléphone malgré un nom écrit autrement
        Client::create(['agency_id' => $this->a->id, 'nom' => 'Diop', 'prenom' => 'Awa', 'telephone' => '+221 77 123 45 67']);
        Tenant::reset();
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function fichier(array $lignes): UploadedFile
    {
        $c = new Spreadsheet();
        $c->getActiveSheet()->fromArray(array_merge([ImportVentes::MODELE], $lignes), null, 'A1');
        $chemin = tempnam(sys_get_temp_dir(), 'imp') . '.xlsx';
        (new Xlsx($c))->save($chemin);

        return new UploadedFile($chemin, 'ventes.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function lignes(): array
    {
        return [
            ['05/01/2026', 'DIOP Awa', '771234567', '', 'Billet', 'Dakar - Paris', 'IMP001', '20/01/2026', 350000, 25000, 375000, 100000],
            ['06/01/2026', 'Moussa Ndiaye', '78 000 00 00', 'Fatou Ndiaye', 'Assurance', 'Assurance Schengen', '', '', 20000, 5000, 25000, ''],
            ['07/01/2026', 'Ibou Fall', '', '', 'Hôtel', 'Terrou-Bi', '', '', '', '', 90000, ''],
            ['', '', '', '', '', '', '', '', '', '', '', ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_manager_checks_then_imports_without_doubles(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $this->get('/api/reservations/import/modele')->assertOk()->assertDownload('modele-import-reservations.xlsx');

        // Vérifier n'écrit rien
        $v = $this->post('/api/reservations/import/verifier', ['fichier' => $this->fichier($this->lignes()), 'annee' => 2026], ['Accept' => 'application/json'])->assertOk();
        $v->assertJsonPath('format', 'modele')->assertJsonPath('nouvelles', 2)->assertJsonPath('lignes', 3);
        $this->assertCount(1, $v->json('a_verifier'), "L'hôtel est à saisir à la main.");
        $this->assertSame(0, Reservation::withoutGlobalScopes()->where('agency_id', $this->a->id)->count());

        $this->post('/api/reservations/import', ['fichier' => $this->fichier($this->lignes()), 'annee' => 2026], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('nouvelles', 2)->assertJsonPath('ecrit', true);
        $resas = Reservation::withoutGlobalScopes()->where('agency_id', $this->a->id)->with(['flightDetails', 'participants'])->orderBy('id')->get();
        $this->assertCount(2, $resas);
        $billet = $resas->firstWhere('type', 'billet_avion');
        $this->assertSame('confirmee', $billet->statut);
        $this->assertEquals([375000, 350000, 25000], [(float) $billet->montant_total, (float) $billet->montant_sous_total, (float) $billet->montant_taxes], 'Prix de vente, achat et frais lus dans leurs colonnes.');
        $this->assertEquals(25000, (float) $resas->firstWhere('type', 'assurance')->montant_total);
        $this->assertSame('2026-01-20', $billet->flightDetails->date_depart?->toDateString() ?? substr((string) $billet->flightDetails->date_depart, 0, 10));
        $this->assertSame('Déjà payé 100 000', $billet->import_paiement);
        $this->assertSame(0, Facture::withoutGlobalScopes()->whereIn('reservation_id', $resas->pluck('id'))->count(), 'Pas de facture : l\'agence dit ce qui est payé.');
        // Le client au même téléphone est repris, pas doublé ; le nouveau garde son téléphone
        $this->assertSame(1, Client::withoutGlobalScopes()->where('agency_id', $this->a->id)->where('nom', 'Diop')->count());
        $this->assertSame((int) Client::withoutGlobalScopes()->where('agency_id', $this->a->id)->where('nom', 'Diop')->value('id'), (int) $billet->client_id);
        $this->assertSame('78 000 00 00', Client::withoutGlobalScopes()->where('agency_id', $this->a->id)->where('nom', 'Moussa Ndiaye')->value('telephone'));

        // Le même fichier une seconde fois : rien de nouveau
        $this->post('/api/reservations/import', ['fichier' => $this->fichier($this->lignes()), 'annee' => 2026], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('nouvelles', 0)->assertJsonPath('connues', 2);
        $this->assertSame(2, Reservation::withoutGlobalScopes()->where('agency_id', $this->a->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function an_unreadable_file_or_an_agent_is_refused(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $sans = $this->fichier([]);
        $c = new Spreadsheet();
        $c->getActiveSheet()->fromArray([['Nom', 'Ville'], ['Awa', 'Dakar']], null, 'A1');
        $chemin = tempnam(sys_get_temp_dir(), 'imp') . '.xlsx';
        (new Xlsx($c))->save($chemin);
        $this->post('/api/reservations/import/verifier', ['fichier' => new UploadedFile($chemin, 'x.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.fichier.0', fn ($m) => str_contains($m, 'titres'));

        $agent = User::create(['agency_id' => $this->a->id, 'nom' => 'A', 'prenom' => 'G', 'role' => User::ROLE_AGENT, 'actif' => true, 'email' => 'ag-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        $this->actingAs($agent, 'sanctum');
        $this->post('/api/reservations/import', ['fichier' => $sans], ['Accept' => 'application/json'])->assertStatus(403);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function visa_lines_become_visa_requests_without_invoice_then_are_sorted(): void
    {
        $this->actingAs($this->owner, 'sanctum');
        $lignes = [
            ['08/01/2026', 'COSEC', '33 800 00 00', 'Mamadou Moustapha Tall', '', 'VISA FRANCE', '', '', 60000, 15000, 75000, 75000],
            ['08/01/2026', 'COSEC', '33 800 00 00', 'Aissatou Ba', 'Visa', 'Schengen', '', '', '', '', 80000, ''],
        ];
        $envoyer = fn (string $url) => $this->post($url, ['fichier' => $this->fichier($lignes), 'annee' => 2026], ['Accept' => 'application/json'])->assertOk();

        $v = $envoyer('/api/reservations/import/verifier')->assertJsonPath('nouvelles', 2)->assertJsonPath('visas', 2);
        $this->assertSame([], $v->json('a_verifier'), 'Les visas ne sont plus à saisir à la main.');
        $this->assertSame(['evisa', 'evisa'], array_column($v->json('apercu'), 'type'));
        $this->assertSame(0, DemandeVisa::withoutGlobalScopes()->where('agency_id', $this->a->id)->count(), "Vérifier n'écrit rien.");

        $envoyer('/api/reservations/import')->assertJsonPath('nouvelles', 2)->assertJsonPath('visas', 2);
        $visas = DemandeVisa::withoutGlobalScopes()->where('agency_id', $this->a->id)->with('demandeurs')->orderBy('id')->get();
        $this->assertCount(2, $visas);
        [$tall, $ba] = [$visas[0], $visas[1]];
        $this->assertSame(['France', 'constitution', '2026-01-08'], [$tall->pays_destination, $tall->statut, $tall->created_at->toDateString()]);
        $this->assertMatchesRegularExpression('/^' . $this->a->ref_prefix . '-VIS-260108-001$/', $tall->reference);
        $this->assertEquals([60000, 15000, 75000], [$tall->frais_consulaires, $tall->frais_service, $tall->montant_total], 'Le total reste celui du fichier.');
        $this->assertSame(['Tall', 'Mamadou Moustapha'], [$tall->demandeurs[0]->nom, $tall->demandeurs[0]->prenom]);
        $this->assertStringContainsString('Paiement noté : Déjà payé 75 000', $tall->notes);
        $this->assertEquals([80000, 0, 80000], [$ba->frais_consulaires, $ba->frais_service, $ba->montant_total]);
        $this->assertSame('Schengen', $ba->pays_destination);
        $this->assertSame(0, Facture::withoutGlobalScopes()->whereIn('demande_visa_id', $visas->pluck('id'))->count(), 'Sans facture, comme les billets importés.');
        $this->assertSame(1, Client::withoutGlobalScopes()->where('agency_id', $this->a->id)->where('nom', 'COSEC')->count());
        $this->assertEquals(0, $this->getJson('/api/dashboard')->json('kpis.reste_a_encaisser'), "Hors du reste à encaisser tant que rien n'est dit.");

        // Le même fichier une seconde fois : rien de nouveau
        $envoyer('/api/reservations/import')->assertJsonPath('nouvelles', 0)->assertJsonPath('connues', 2);
        $this->assertSame(2, DemandeVisa::withoutGlobalScopes()->where('agency_id', $this->a->id)->count());

        // Ventes sans facture : les visas y sont, et se trient comme les billets
        $t = $this->getJson('/api/factures/a-trier')->assertOk()->json();
        $this->assertSame([2, 2], [$t['total'], $t['visas']]);
        $ligne = collect($t['groupes'][0]['lignes'])->firstWhere('id', $tall->id);
        $this->assertSame(['visa', 'Déjà payé 75 000', 'France'], [$ligne['kind'], $ligne['indication'], $ligne['detail']]);
        $r = $this->postJson('/api/factures/trier', ['mode_paiement' => 'especes', 'lignes' => [
            ['id' => $tall->id, 'kind' => 'visa', 'etat' => 'payee'], ['id' => $ba->id, 'kind' => 'visa', 'etat' => 'due'],
        ]])->assertOk()->json();
        $this->assertCount(2, $r['faites']);
        $f = fn ($x) => Facture::withoutGlobalScopes()->where('demande_visa_id', $x->id)->first();
        $this->assertSame(['paye_totalement', '2026-01-08'], [$f($tall)->statut, $f($tall)->date_facture->toDateString()]);
        $this->assertSame('emis', $f($ba)->statut);
        $this->assertEquals(0, $this->getJson("/api/demandes-visa/{$tall->id}")->json('reste'));
        $this->assertSame(0, $this->getJson('/api/factures/a-trier')->json('total'));
        $this->assertEquals(80000, $this->getJson('/api/dashboard')->json('kpis.reste_a_encaisser'));
        // Une vente d'une autre agence ou inconnue est refusée
        $this->postJson('/api/factures/trier', ['mode_paiement' => 'especes', 'lignes' => [['id' => 999999, 'kind' => 'visa', 'etat' => 'payee']]])->assertStatus(422);
    }
}
