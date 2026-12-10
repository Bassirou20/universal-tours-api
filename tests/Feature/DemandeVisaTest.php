<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\DemandeVisa;
use App\Models\EvisaDocument;
use App\Models\Facture;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Demandes de visa (entité à part entière) :
 *   - création : demandeurs, référence, montant = (consulaires + service) × demandeurs, facture ;
 *   - mise à jour : synchronisation des demandeurs et du montant de la facture ;
 *   - étapes du dossier et décision par demandeur ;
 *   - photo d'identité et pièces (stockage privé, contrat sans fuite) ;
 *   - encaissement, suppression protégée, isolation entre agences ;
 *   - la réservation de type « evisa » n'est plus acceptée.
 *
 * Convention projet : DB live + DatabaseTransactions (TestCase), disque faké.
 */
class DemandeVisaTest extends TestCase
{
    private User $owner;
    private int $agencyId;
    private Client $client;

    private const DOC_KEYS = [
        'id', 'reservation_id', 'demande_visa_id', 'demandeur_id', 'client_id', 'type', 'label', 'statut',
        'original_name', 'mime_type', 'size', 'notes', 'depose_par_client', 'motif_rejet', 'uploaded_by',
        'download_url', 'created_at', 'updated_at',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Storage::fake('local');

        $agency = $this->makeAgency();
        $this->agencyId = $agency->id;
        $this->owner = $this->makeOwner($agency->id);

        Tenant::set($this->agencyId, false);
        $this->client = Client::create([
            'agency_id' => $this->agencyId,
            'nom'       => 'Diallo',
            'prenom'    => 'Awa',
            'email'     => 'client-' . Str::lower(Str::random(10)) . '@test.local',
        ]);
        Tenant::reset();
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function makeAgency(): Agency
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        return Agency::create([
            'name'            => 'Visa ' . Str::random(4),
            'slug'            => 'visa-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $prefix,
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);
    }

    private function makeOwner(int $agencyId): User
    {
        return User::create([
            'agency_id' => $agencyId,
            'nom'       => 'Owner',
            'prenom'    => 'Visa',
            'email'     => 'owner-' . Str::lower(Str::random(10)) . '@test.local',
            'password'  => Hash::make('password'),
            'role'      => User::ROLE_OWNER,
            'actif'     => true,
        ]);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'client_id'         => $this->client->id,
            'pays_destination'  => 'France',
            'type_visa'         => 'tourisme',
            'date_voyage'       => now()->addMonth()->toDateString(),
            'date_retour'       => now()->addMonths(2)->toDateString(),
            'frais_consulaires' => 50000,
            'frais_service'     => 15000,
            'demandeurs'        => [
                ['nom' => 'Diallo', 'prenom' => 'Awa', 'nationalite' => 'Sénégalaise', 'date_naissance' => '1990-04-12',
                 'passeport_numero' => 'A1234567', 'passeport_expiration' => now()->addYears(3)->toDateString(),
                 'telephone' => '770000000', 'email' => 'awa@test.local'],
                ['nom' => 'Diallo', 'prenom' => 'Moussa', 'passeport_numero' => 'B7654321',
                 // expire 3 mois après le retour → alerte « moins de 6 mois »
                 'passeport_expiration' => now()->addMonths(5)->toDateString()],
            ],
        ], $override);
    }

    private function createDemande(array $override = []): array
    {
        return $this->postJson('/api/demandes-visa', $this->payload($override))->assertStatus(201)->json();
    }

    // ── Création ────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function store_creates_dossier_demandeurs_reference_and_invoice(): void
    {
        $body = $this->createDemande();

        $this->assertMatchesRegularExpression('/^[A-Z0-9]{2,5}-VIS-\d{6}-\d{3}$/', $body['reference']);
        $this->assertSame('constitution', $body['statut']);
        $this->assertCount(2, $body['demandeurs']);
        $this->assertSame('Awa', $body['demandeurs'][0]['prenom']);
        $this->assertArrayNotHasKey('photo_path', $body['demandeurs'][0]);
        $this->assertFalse($body['demandeurs'][0]['has_photo']);

        // (50 000 + 15 000) × 2 demandeurs
        $this->assertEquals(130000, $body['montant_total']);
        $this->assertNotNull($body['facture']);
        $this->assertEquals(130000, $body['facture']['montant_total']);
        $this->assertSame('emis', $body['facture']['statut']);
        $this->assertEquals(130000, $body['reste']);

        $facture = Facture::withoutGlobalScopes()->find($body['facture']['id']);
        $this->assertSame($body['id'], (int) $facture->demande_visa_id);
        $this->assertNull($facture->reservation_id);

        // Passeport de Moussa : moins de 6 mois après le retour
        $this->assertCount(1, $body['alertes']);
        $this->assertSame($body['demandeurs'][1]['id'], $body['alertes'][0]['demandeur_id']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function minimal_creation_then_complete_a_demandeur_from_the_fiche(): void
    {
        // Création rapide : client, pays, noms, tarif — rien d'autre
        $body = $this->postJson('/api/demandes-visa', [
            'client_id' => $this->client->id, 'pays_destination' => 'Canada',
            'frais_consulaires' => 60000, 'frais_service' => 20000,
            'demandeurs' => [['prenom' => 'Awa', 'nom' => 'Diallo'], ['prenom' => 'Mame Diarra', 'nom' => 'Ndiaye']],
        ])->assertStatus(201)->json();
        $this->assertEquals(160000, $body['montant_total']);

        $d = $body['demandeurs'][1];
        $res = $this->patchJson("/api/demandes-visa/{$body['id']}/demandeurs/{$d['id']}", [
            'passeport_numero' => 'C1112223', 'passeport_expiration' => now()->addYears(4)->toDateString(),
            'date_naissance' => '1998-02-03', 'nationalite' => 'Sénégalaise',
        ])->assertStatus(200)->json();
        $this->assertSame('C1112223', $res['demandeurs'][1]['passeport_numero']);
        $this->assertSame('Ndiaye', $res['demandeurs'][1]['nom'], 'Les champs non envoyés restent inchangés.');

        // Renommer via le dossier (id conservé) ne vide pas le passeport
        $res = $this->putJson("/api/demandes-visa/{$body['id']}", ['demandeurs' => [
            ['id' => $body['demandeurs'][0]['id'], 'prenom' => 'Awa', 'nom' => 'Diallo'],
            ['id' => $d['id'], 'prenom' => 'Mame Diarra', 'nom' => 'Ndiaye Sarr'],
        ]])->assertStatus(200)->json();
        $this->assertSame('C1112223', $res['demandeurs'][1]['passeport_numero']);

        $this->patchJson("/api/demandes-visa/{$body['id']}/demandeurs/{$d['id']}", ['email' => 'pas-un-email'])
            ->assertStatus(422)->assertJsonValidationErrors(['email']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function store_requires_client_destination_and_demandeurs(): void
    {
        $this->postJson('/api/demandes-visa', ['demandeurs' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['client_id', 'pays_destination', 'demandeurs']);

        $this->postJson('/api/demandes-visa', $this->payload(['demandeurs' => [['prenom' => 'Sans nom']]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['demandeurs.0.nom']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function evisa_is_no_longer_a_reservation_type(): void
    {
        $this->postJson('/api/reservations', [
            'type'          => 'evisa',
            'client_id'     => $this->client->id,
            'evisa_details' => ['pays_destination' => 'France'],
        ])->assertStatus(422)->assertJsonValidationErrors(['type']);
    }

    // ── Mise à jour ─────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function update_syncs_demandeurs_and_invoice_amount(): void
    {
        $body = $this->createDemande();
        $awa = $body['demandeurs'][0];

        $res = $this->putJson("/api/demandes-visa/{$body['id']}", [
            'frais_service' => 20000,
            'demandeurs'    => [
                ['id' => $awa['id'], 'nom' => 'Diallo', 'prenom' => 'Awa', 'profession' => 'Comptable'],
                ['nom' => 'Ba', 'prenom' => 'Fatou'],
                ['nom' => 'Ba', 'prenom' => 'Ali'],
            ],
        ])->assertStatus(200)->json();

        $this->assertCount(3, $res['demandeurs']);
        $this->assertSame($awa['id'], $res['demandeurs'][0]['id'], "L'identifiant existant est conservé.");
        $this->assertSame('Comptable', $res['demandeurs'][0]['profession']);
        $this->assertNotContains($body['demandeurs'][1]['id'], array_column($res['demandeurs'], 'id'), 'Moussa a été retiré.');
        // (50 000 + 20 000) × 3
        $this->assertEquals(210000, $res['montant_total']);
        $this->assertEquals(210000, $res['facture']['montant_total']);
        $this->assertSame($body['facture']['id'], $res['facture']['id'], 'Une seule facture par dossier.');
    }

    // ── Étapes et décisions ─────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function statut_sets_step_dates_and_decisions_close_the_dossier(): void
    {
        $body = $this->createDemande();

        $res = $this->patchJson("/api/demandes-visa/{$body['id']}/statut", ['statut' => 'depose'])
            ->assertStatus(200)->json();
        $this->assertSame('depose', $res['statut']);
        $this->assertSame(now()->toDateString(), $res['date_depot']);

        [$awa, $moussa] = $res['demandeurs'];
        $res = $this->patchJson("/api/demandes-visa/{$body['id']}/demandeurs/{$awa['id']}/decision", [
            'decision' => 'accorde', 'visa_numero' => 'FR998877',
            'visa_debut' => now()->addMonth()->toDateString(), 'visa_fin' => now()->addMonths(4)->toDateString(),
        ])->assertStatus(200)->json();
        $this->assertSame('depose', $res['statut'], 'Une décision sur deux : le dossier reste ouvert.');

        $res = $this->patchJson("/api/demandes-visa/{$body['id']}/demandeurs/{$moussa['id']}/decision", [
            'decision' => 'refuse', 'motif_refus' => 'Justificatifs insuffisants',
        ])->assertStatus(200)->json();
        $this->assertSame('decide', $res['statut'], 'Toutes les décisions rendues → « Décision rendue ».');
        $this->assertSame(now()->toDateString(), $res['date_decision']);
        $this->assertSame('accorde', $res['demandeurs'][0]['decision']);
        $this->assertSame('FR998877', $res['demandeurs'][0]['visa_numero']);
        $this->assertSame('refuse', $res['demandeurs'][1]['decision']);
        $this->assertSame('Justificatifs insuffisants', $res['demandeurs'][1]['motif_refus']);

        $this->patchJson("/api/demandes-visa/{$body['id']}/statut", ['statut' => 'inconnu'])->assertStatus(422);
    }

    // ── Photo et pièces ─────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function photo_is_stored_privately_and_served_through_the_api(): void
    {
        $body = $this->createDemande();
        $d = $body['demandeurs'][0];
        $url = "/api/demandes-visa/{$body['id']}/demandeurs/{$d['id']}/photo";

        $this->post($url, ['photo' => UploadedFile::fake()->image('awa.jpg', 350, 450)], ['Accept' => 'application/json'])
            ->assertStatus(200)->assertJson(['has_photo' => true]);
        $this->get($url)->assertStatus(200);

        $res = $this->getJson("/api/demandes-visa/{$body['id']}")->json();
        $this->assertTrue($res['demandeurs'][0]['has_photo']);

        $this->post($url, ['photo' => UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->deleteJson($url)->assertStatus(204);
        $this->getJson($url)->assertStatus(404);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function documents_are_attached_to_a_demandeur_and_tracked_in_the_checklist(): void
    {
        $body = $this->createDemande();
        $d = $body['demandeurs'][0];

        $doc = $this->post("/api/demandes-visa/{$body['id']}/documents", [
            'file' => UploadedFile::fake()->create('passeport.pdf', 120, 'application/pdf'),
            'type' => EvisaDocument::TYPE_PASSEPORT,
            'demandeur_id' => $d['id'],
        ], ['Accept' => 'application/json'])->assertStatus(201)->json();

        $this->assertEqualsCanonicalizing(self::DOC_KEYS, array_keys($doc));
        foreach (['path', 'disk', 'agency_id'] as $interne) {
            $this->assertArrayNotHasKey($interne, $doc);
        }
        $this->assertSame($body['id'], $doc['demande_visa_id']);
        $this->assertSame($d['id'], $doc['demandeur_id']);
        $this->assertSame($this->client->id, $doc['client_id']);

        $stored = EvisaDocument::withoutGlobalScopes()->find($doc['id']);
        Storage::disk('local')->assertExists($stored->path);
        $this->assertStringStartsWith("visas/agency_{$this->agencyId}/demande_{$body['id']}", $stored->path);

        $res = $this->getJson("/api/demandes-visa/{$body['id']}")->json();
        $this->assertSame(['passeport'], $res['pieces'][$d['id']]['presentes']);
        $this->assertSame([], $res['pieces'][$body['demandeurs'][1]['id']]['presentes']);

        $this->getJson("/api/evisa-documents/{$doc['id']}/download")->assertStatus(200)->assertHeader('content-disposition');
        $this->patchJson("/api/evisa-documents/{$doc['id']}", ['statut' => EvisaDocument::STATUT_VALIDE])
            ->assertStatus(200)->assertJson(['statut' => EvisaDocument::STATUT_VALIDE]);
        $this->assertCount(1, $this->getJson("/api/demandes-visa/{$body['id']}/documents")->json());

        // Format refusé
        $this->post("/api/demandes-visa/{$body['id']}/documents", [
            'file' => UploadedFile::fake()->create('virus.txt', 10, 'text/plain'),
            'type' => EvisaDocument::TYPE_PASSEPORT,
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['file']);
    }

    // ── Encaissement et suppression ─────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function encaisser_records_payment_and_blocks_deletion(): void
    {
        $body = $this->createDemande();

        $res = $this->postJson("/api/demandes-visa/{$body['id']}/encaisser", [
            'montant' => 30000, 'mode_paiement' => 'especes',
        ])->assertStatus(201)->json();
        $this->assertEquals(30000, $res['paye']);
        $this->assertEquals(100000, $res['reste']);
        $this->assertCount(1, $res['paiements']);

        $row = collect($this->getJson('/api/demandes-visa')->assertStatus(200)->json('data'))->firstWhere('id', $body['id']);
        $this->assertEquals(30000, $row['paye']);
        $this->assertSame(2, $row['demandeurs_count']);

        $this->deleteJson("/api/demandes-visa/{$body['id']}")->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function destroy_without_payment_cancels_the_invoice(): void
    {
        $body = $this->createDemande();
        $this->deleteJson("/api/demandes-visa/{$body['id']}")->assertStatus(200);

        $this->getJson("/api/demandes-visa/{$body['id']}")->assertStatus(404);
        $this->assertSame('annule', Facture::withoutGlobalScopes()->find($body['facture']['id'])->statut);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function cancelling_then_reopening_follows_the_invoice(): void
    {
        $body = $this->createDemande();
        $factureId = $body['facture']['id'];

        $this->patchJson("/api/demandes-visa/{$body['id']}/statut", ['statut' => 'annule'])->assertStatus(200);
        $this->assertSame('annule', Facture::withoutGlobalScopes()->find($factureId)->statut);

        $res = $this->patchJson("/api/demandes-visa/{$body['id']}/statut", ['statut' => 'constitution'])->assertStatus(200)->json();
        $this->assertSame('emis', Facture::withoutGlobalScopes()->find($factureId)->statut);
        $this->assertSame($factureId, $res['facture']['id']);
    }

    // ── Liste, recherche, isolation ─────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function index_filters_by_search_and_statut(): void
    {
        $a = $this->createDemande();
        $b = $this->createDemande(['pays_destination' => 'Canada', 'demandeurs' => [['nom' => 'Sow', 'passeport_numero' => 'ZX000111']]]);
        $this->patchJson("/api/demandes-visa/{$b['id']}/statut", ['statut' => 'en_traitement'])->assertStatus(200);

        $ids = fn (string $qs) => collect($this->getJson('/api/demandes-visa?' . $qs)->assertStatus(200)->json('data'))->pluck('id');

        $this->assertTrue($ids('search=ZX000111')->contains($b['id']));
        $this->assertFalse($ids('search=ZX000111')->contains($a['id']));
        $this->assertTrue($ids('statut=en_traitement')->contains($b['id']));
        $this->assertFalse($ids('statut=en_traitement')->contains($a['id']));

        $search = $this->getJson('/api/search?q=' . urlencode($b['reference']))->assertStatus(200)->json('visas');
        $this->assertSame($b['id'], $search[0]['id']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function index_returns_counts_unpaid_filter_sort_and_document_progress(): void
    {
        $a = $this->createDemande(['date_voyage' => now()->addMonths(3)->toDateString(), 'date_retour' => now()->addMonths(4)->toDateString()]);
        $b = $this->createDemande(['date_voyage' => now()->addDays(10)->toDateString(), 'date_retour' => now()->addDays(20)->toDateString()]);
        $this->patchJson("/api/demandes-visa/{$b['id']}/statut", ['statut' => 'depose'])->assertStatus(200);
        // A est soldée, B reste due
        $this->postJson("/api/demandes-visa/{$a['id']}/encaisser", ['montant' => 130000, 'mode_paiement' => 'especes'])->assertStatus(201);
        $this->post("/api/demandes-visa/{$b['id']}/documents", [
            'file' => UploadedFile::fake()->create('p.pdf', 20, 'application/pdf'), 'type' => EvisaDocument::TYPE_PASSEPORT,
            'demandeur_id' => $b['demandeurs'][0]['id'],
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $res = $this->getJson('/api/demandes-visa?tri=depart')->assertStatus(200)->json();
        $this->assertSame(1, $res['counts']['constitution']);
        $this->assertSame(1, $res['counts']['depose']);
        $this->assertSame(1, $res['impayes']['nombre']);
        $this->assertEquals(130000, $res['impayes']['reste']);
        $this->assertSame([$b['id'], $a['id']], array_column($res['data'], 'id'), 'Départ le plus proche en premier.');

        // Un départ déjà passé passe après les départs à venir
        $c = $this->createDemande(['date_voyage' => now()->subDays(3)->toDateString(), 'date_retour' => now()->addDays(5)->toDateString()]);
        $ordre = array_column($this->getJson('/api/demandes-visa?tri=depart')->json('data'), 'id');
        $this->assertSame([$b['id'], $a['id'], $c['id']], $ordre);

        $rowB = $res['data'][0];
        $this->assertSame(1, $rowB['pieces_presentes']);
        $this->assertSame(8, $rowB['pieces_requises']);
        $this->assertEquals(0, $rowB['paye']);
        $this->assertEquals(130000, $res['data'][1]['paye']);

        $impayes = $this->getJson('/api/demandes-visa?impaye=1')->assertStatus(200)->json('data');
        $this->assertEqualsCanonicalizing([$b['id'], $c['id']], array_column($impayes, 'id'), 'A, soldée, est exclue.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function another_agency_cannot_see_or_touch_the_dossier(): void
    {
        $body = $this->createDemande();
        $doc = $this->post("/api/demandes-visa/{$body['id']}/documents", [
            'file' => UploadedFile::fake()->create('passeport.pdf', 50, 'application/pdf'),
            'type' => EvisaDocument::TYPE_PASSEPORT,
        ], ['Accept' => 'application/json'])->assertStatus(201)->json();

        $this->actingAs($this->makeOwner($this->makeAgency()->id), 'sanctum');
        $d = $body['demandeurs'][0]['id'];

        $this->getJson("/api/demandes-visa/{$body['id']}")->assertStatus(404);
        $this->putJson("/api/demandes-visa/{$body['id']}", ['notes' => 'x'])->assertStatus(404);
        $this->getJson("/api/demandes-visa/{$body['id']}/demandeurs/{$d}/photo")->assertStatus(404);
        $this->getJson("/api/evisa-documents/{$doc['id']}/download")->assertStatus(404);
        $this->assertFalse(collect($this->getJson('/api/demandes-visa')->json('data'))->pluck('id')->contains($body['id']));
    }
}
