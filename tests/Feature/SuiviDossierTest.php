<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\DocumentSuivi;
use App\Models\Facture;
use App\Models\LienSuivi;
use App\Models\Paiement;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lien de suivi d'un dossier client : un seul lien pour tous les achats, l'argent
 * de tout le dossier (ou de sa facture unique), ses échéances, sans rien de confidentiel.
 */
class SuiviDossierTest extends TestCase
{
    private Agency $agence;
    private User $owner;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Storage::fake('local');
        Mail::fake();
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $this->agence = Agency::create([
            'name' => 'Suivi dossier ' . Str::random(4), 'slug' => 'sdos-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
            'phone' => '+221 77 111 22 33', 'paiement_mobile' => '77 111 22 33',
        ]);
        $this->owner = User::create([
            'agency_id' => $this->agence->id, 'nom' => 'Owner', 'prenom' => 'Test', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'sdos-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
        Tenant::set($this->agence->id, false);
        $this->client = Client::create(['agency_id' => $this->agence->id, 'nom' => 'Ndiaye', 'prenom' => 'Aminata', 'telephone' => '771234567',
            'email' => Str::lower(Str::random(8)) . '@client.test']);
        Tenant::reset();
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function billet(string $arrivee, int $acompte): array
    {
        $r = $this->postJson('/api/reservations', [
            'type' => 'billet_avion', 'client_id' => $this->client->id, 'passenger_is_client' => true,
            'montant_sous_total' => 431111, 'montant_taxes' => 43889, 'montant_total' => 475000, 'notes' => 'NOTE-INTERNE-SECRETE',
            'flight_details' => ['ville_depart' => 'Dakar', 'ville_arrivee' => $arrivee, 'date_depart' => now()->addDays(20)->toDateString(), 'compagnie' => 'Air Test', 'pnr' => 'P' . Str::upper(Str::random(5))],
        ])->assertCreated()->json();
        $this->postJson("/api/reservations/{$r['id']}/encaisser", ['montant' => $acompte, 'mode_paiement' => 'wave'])->assertSuccessful();

        return $r;
    }

    private function visa(): array
    {
        return $this->postJson('/api/demandes-visa', [
            'client_id' => $this->client->id, 'pays_destination' => 'France', 'type_visa' => 'tourisme', 'date_voyage' => now()->addDays(20)->toDateString(),
            'frais_consulaires' => 60000, 'frais_service' => 30000, 'notes' => 'NOTE-INTERNE-SECRETE',
            'demandeurs' => [['nom' => 'Diop', 'prenom' => 'Moussa', 'passeport_numero' => 'PASSEPORT-9911']],
        ])->assertCreated()->json();
    }

    /** Un dossier avec deux billets payés en partie et un visa. */
    private function dossier(): array
    {
        $paris = $this->billet('Paris', 200000);
        $rome = $this->billet('Rome', 75000);
        $visa = $this->visa();
        $d = $this->postJson('/api/dossiers', ['client_id' => $this->client->id, 'titre' => 'Vacances en Europe', 'elements' => [
            ['type' => 'reservation', 'id' => $paris['id']], ['type' => 'reservation', 'id' => $rome['id']], ['type' => 'visa', 'id' => $visa['id']],
        ]])->assertCreated()->json();

        return [$d, $paris, $rome, $visa];
    }

    private function lien(string $type, int $id): string
    {
        return $this->postJson("/api/dossiers/{$type}/{$id}/suivi/lien")->assertCreated()->json('lien.token');
    }

    private function enClient(): void
    {
        Auth::forgetGuards();
        Tenant::reset();
    }

    private function enAgent(?User $u = null): void
    {
        $this->actingAs($u ?? $this->owner, 'sanctum');
    }

    private function totalVisa(int $visaId): float
    {
        return (float) Facture::withoutGlobalScopes()->where('demande_visa_id', $visaId)->where('statut', '!=', 'annule')->sum('montant_total');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function one_link_shows_every_purchase_and_the_money_of_the_whole_file(): void
    {
        [$d, $paris, $rome, $visa] = $this->dossier();
        $token = $this->lien('dossier', $d['id']);
        $this->assertSame($token, $this->lien('dossier', $d['id']), 'Redemander le lien rend le même.');
        $this->assertNotNull(LienSuivi::withoutGlobalScopes()->where('dossier_id', $d['id'])->first());

        $this->enClient();
        $res = $this->getJson("/api/suivi/{$token}")->assertOk()
            ->assertJsonPath('type', 'dossier')->assertJsonPath('reference', $d['reference'])->assertJsonPath('titre', 'Vacances en Europe')
            ->assertJsonPath('annule', false)->assertJsonCount(3, 'elements')
            ->assertJsonPath('nature', 'Dossier')->assertJsonPath('depart', now()->addDays(20)->toDateString());
        $titres = collect($res->json('elements'))->pluck('titre')->all();
        $this->assertContains('Dakar – Paris', $titres);
        $this->assertContains('Visa France', $titres);
        $visaVu = collect($res->json('elements'))->firstWhere('type', 'visa');
        $this->assertSame(4, $visaVu['pieces']['total']);
        $this->assertSame(2, collect($res->json('elements'))->firstWhere('titre', 'Dakar – Rome')['etapes']['courante']);

        // Tout le dossier : deux billets et le visa, moins ce qui est déjà payé
        $total = 950000 + $this->totalVisa($visa['id']);
        $this->assertEquals($total, $res->json('reglement.total'));
        $this->assertEquals(275000, $res->json('reglement.paye'));
        $this->assertEquals($total - 275000, $res->json('reglement.reste'));
        $this->assertCount(2, $res->json('paiements'));
        $this->assertSame([], $res->json('echeances'));

        $brut = $res->getContent();
        foreach (['431111', '43889', 'NOTE-INTERNE-SECRETE', 'PASSEPORT-9911', $this->client->email, 'montant_sous_total'] as $secret) {
            $this->assertStringNotContainsString($secret, $brut, "« {$secret} » ne doit jamais sortir.");
        }

        // Factures et reçus des achats du dossier s'ouvrent par ce lien
        $factures = collect($res->json('documents'))->where('kind', 'facture');
        $this->assertGreaterThanOrEqual(2, $factures->count());
        $this->get("/api/suivi/{$token}/factures/{$factures->first()['id']}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get("/api/suivi/{$token}/paiements/{$res->json('paiements.0.id')}/recu")->assertOk()->assertHeader('content-type', 'application/pdf');

        // Une pièce de visa se dépose pour la bonne demande
        $moussa = $visaVu['pieces']['demandeurs'][0]['id'];
        $envoi = fn (array $p) => $this->post("/api/suivi/{$token}/pieces", $p + ['file' => UploadedFile::fake()->image('p.jpg')], ['Accept' => 'application/json']);
        $envoi(['type' => 'passeport', 'demandeur_id' => $moussa])->assertStatus(422);
        $envoi(['type' => 'passeport', 'demandeur_id' => $moussa, 'demande_visa_id' => 999999999])->assertStatus(422);
        $vu = $envoi(['type' => 'passeport', 'demandeur_id' => $moussa, 'demande_visa_id' => $visa['id']])->assertCreated();
        $this->assertSame('verification', collect($vu->json('elements'))->firstWhere('type', 'visa')['pieces']['demandeurs'][0]['pieces'][0]['etat']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function documents_of_each_purchase_and_of_the_file_reach_the_client(): void
    {
        [$d, $paris] = $this->dossier();
        $token = $this->lien('dossier', $d['id']);
        $this->post("/api/dossiers/reservation/{$paris['id']}/suivi/documents", ['file' => UploadedFile::fake()->create('billet.pdf', 50, 'application/pdf'), 'categorie' => 'billet'], ['Accept' => 'application/json'])->assertCreated();
        $this->post("/api/dossiers/dossier/{$d['id']}/suivi/documents", ['file' => UploadedFile::fake()->create('programme.pdf', 50, 'application/pdf'), 'categorie' => 'programme', 'label' => 'Programme du séjour'], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonCount(1, 'documents');
        $programme = DocumentSuivi::withoutGlobalScopes()->where('dossier_id', $d['id'])->first();
        $billet = DocumentSuivi::withoutGlobalScopes()->where('reservation_id', $paris['id'])->first();
        $this->assertStringContainsString("dossier_{$d['id']}", $programme->path);

        $this->enClient();
        $docs = collect($this->getJson("/api/suivi/{$token}")->json('documents'))->where('kind', 'document');
        $this->assertEqualsCanonicalizing(['Billet', 'Programme du séjour'], $docs->pluck('libelle')->all());
        $this->get("/api/suivi/{$token}/documents/{$billet->id}")->assertOk();
        $this->get("/api/suivi/{$token}/documents/{$programme->id}")->assertOk();

        // Le lien du billet seul n'ouvre pas les documents du reste du dossier
        $this->enAgent();
        $seul = $this->lien('reservation', $paris['id']);
        $this->enClient();
        $this->getJson("/api/suivi/{$seul}/documents/{$programme->id}")->assertNotFound();

        // Une autre agence ne voit rien
        $this->enAgent();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $b = Agency::create(['name' => 'Autre ' . $p, 'slug' => 'autre-' . Str::lower(Str::random(8)), 'ref_prefix' => $p,
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $intrus = User::create(['agency_id' => $b->id, 'nom' => 'I', 'prenom' => 'I', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'intrus-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        $this->enAgent($intrus);
        $this->getJson("/api/dossiers/dossier/{$d['id']}/suivi")->assertNotFound();
        $this->postJson("/api/dossiers/dossier/{$d['id']}/suivi/lien")->assertNotFound();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_proof_on_a_file_without_single_invoice_goes_to_the_invoice_the_agent_picks(): void
    {
        [$d, $paris] = $this->dossier();
        $token = $this->lien('dossier', $d['id']);
        $this->enClient();
        $this->post("/api/suivi/{$token}/justificatifs", ['file' => UploadedFile::fake()->image('wave.jpg'), 'montant' => 100000], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('justificatifs.0.statut', 'en_verification');
        $doc = DocumentSuivi::withoutGlobalScopes()->where('dossier_id', $d['id'])->firstOrFail();
        $this->assertStringContainsString("dossier_{$d['id']}", $doc->path);

        $this->enAgent();
        $vu = $this->getJson("/api/dossiers/dossier/{$d['id']}/suivi")->assertOk()->assertJsonPath('facture_dossier', null);
        $this->assertGreaterThanOrEqual(2, count($vu->json('factures_a_regler')));
        $this->postJson("/api/suivi-documents/{$doc->id}/valider", ['montant' => 100000, 'mode_paiement' => 'wave'])
            ->assertStatus(422)->assertJsonPath('message', 'Choisissez la facture que ce paiement règle.');
        $etrangere = Facture::withoutGlobalScopes()->where('agency_id', '!=', $this->agence->id)->value('id') ?? 999999999;
        $this->postJson("/api/suivi-documents/{$doc->id}/valider", ['montant' => 100000, 'mode_paiement' => 'wave', 'facture_id' => $etrangere])->assertStatus(422);

        $fParis = Facture::withoutGlobalScopes()->where('reservation_id', $paris['id'])->firstOrFail();
        $this->postJson("/api/suivi-documents/{$doc->id}/valider", ['montant' => 100000, 'mode_paiement' => 'wave', 'facture_id' => $fParis->id])
            ->assertOk()->assertJsonPath('justificatifs.0.statut', 'valide');
        $this->assertEquals(300000, Paiement::withoutGlobalScopes()->where('facture_id', $fParis->id)->where('statut', 'recu')->sum('montant'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function with_a_single_invoice_the_client_follows_it_with_its_instalments(): void
    {
        [$d, $paris, $rome, $visa] = $this->dossier();
        $g = $this->postJson("/api/dossiers/{$d['id']}/facture")->assertCreated()->json('facture');
        $groupe = Facture::withoutGlobalScopes()->findOrFail($g['id']);
        $total = (float) $groupe->montant_total;
        $this->assertEquals(950000 + $this->totalVisa($visa['id']), $total);

        // Deux échéances : la moitié du reste dans 10 jours, le solde dans 30
        $reste = $total - 275000;
        $this->putJson("/api/factures/{$g['id']}/echeances", ['echeances' => [
            ['date' => now()->subDay()->toDateString(), 'montant' => 275000, 'libelle' => 'Acompte'],
            ['date' => now()->addDays(10)->toDateString(), 'montant' => round($reste / 2), 'libelle' => 'Versement 2'],
            ['date' => now()->addDays(30)->toDateString(), 'montant' => $total - 275000 - round($reste / 2), 'libelle' => 'Solde'],
        ]])->assertOk();
        $this->postJson("/api/factures/{$g['id']}/paiements", ['montant' => 250000, 'mode_paiement' => 'wave', 'reference' => 'W-9'])->assertCreated();

        $token = $this->lien('dossier', $d['id']);
        $this->enClient();
        $res = $this->getJson("/api/suivi/{$token}")->assertOk();
        $this->assertEquals($total, $res->json('reglement.total'));
        $this->assertEquals(525000, $res->json('reglement.paye'));
        $factures = collect($res->json('documents'))->where('kind', 'facture')->values();
        $this->assertCount(1, $factures, 'Le client ne voit plus que la facture du dossier.');
        $this->assertSame('Facture du dossier ' . $groupe->numero, $factures[0]['libelle']);
        // Le versement réparti reste une seule ligne
        $this->assertSame(250000, (int) $res->json('paiements.0.montant'));
        $this->assertCount(3, $res->json('paiements'));
        $this->assertSame(['payee', 'partielle', 'a_venir'], array_column($res->json('echeances'), 'etat'));
        $this->assertSame($groupe->numero, $res->json('echeances.0.facture'));

        $pdf = $this->get("/api/suivi/{$token}/factures/{$groupe->id}/pdf")->assertOk();
        $this->get("/api/suivi/{$token}/paiements/{$res->json('paiements.0.id')}/recu")->assertOk();
        $enfant = Facture::withoutGlobalScopes()->where('reservation_id', $paris['id'])->firstOrFail();
        $this->getJson("/api/suivi/{$token}/factures/{$enfant->id}/pdf")->assertNotFound();

        // Le lien du billet seul montre aussi la facture du dossier
        $this->enAgent();
        $seul = $this->lien('reservation', $rome['id']);
        $this->enClient();
        $vu = $this->getJson("/api/suivi/{$seul}")->assertOk()->assertJsonPath('facture_dossier.numero', $groupe->numero)
            ->assertJsonPath('facture_dossier.reference', $d['reference']);
        $this->assertSame([$groupe->id], collect($vu->json('documents'))->where('kind', 'facture')->pluck('id')->values()->all());
        $this->assertEquals($total - 525000, $vu->json('reglement.reste'));
        $this->assertCount(3, $vu->json('echeances'));
        $this->getJson("/api/suivi/{$seul}/factures/{$enfant->id}/pdf")->assertNotFound();

        // Un justificatif validé s'enregistre sur la facture du dossier, réparti
        $this->post("/api/suivi/{$token}/justificatifs", ['file' => UploadedFile::fake()->image('w.png'), 'montant' => 100000], ['Accept' => 'application/json'])->assertCreated();
        $doc = DocumentSuivi::withoutGlobalScopes()->where('dossier_id', $d['id'])->firstOrFail();
        $this->enAgent();
        $this->getJson("/api/dossiers/dossier/{$d['id']}/suivi")->assertJsonPath('facture_dossier.id', $groupe->id)->assertJsonPath('factures_a_regler', null);
        $this->postJson("/api/suivi-documents/{$doc->id}/valider", ['montant' => 100000, 'mode_paiement' => 'orange_money'])->assertOk();
        $this->assertNotNull(Paiement::withoutGlobalScopes()->findOrFail(DocumentSuivi::withoutGlobalScopes()->findOrFail($doc->id)->paiement_id)->lot);
        $this->enClient();
        $this->assertEquals(625000, $this->getJson("/api/suivi/{$token}")->json('reglement.paye'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_single_invoice_pdf_lists_each_purchase_and_the_schedule(): void
    {
        [$d, $paris, $rome] = $this->dossier();
        $g = $this->postJson("/api/dossiers/{$d['id']}/facture")->assertCreated()->json('facture');
        $groupe = Facture::withoutGlobalScopes()->findOrFail($g['id']);
        $this->putJson("/api/factures/{$g['id']}/echeances", ['echeances' => [
            ['date' => now()->addDays(5)->toDateString(), 'montant' => 500000, 'libelle' => 'Acompte'],
            ['date' => now()->addDays(15)->toDateString(), 'montant' => (float) $groupe->montant_total - 500000, 'libelle' => 'Solde'],
        ]])->assertOk();

        Tenant::set($this->agence->id, false);
        $controleur = app(\App\Http\Controllers\API\FactureController::class);
        $html = (function (Facture $f) {
            $f->load(self::DETAIL);
            $pay = $this->payMeta($f);

            return view('pdf.facture', [
                'facture' => $f, 'pay' => $pay, 'logoPath' => null, 'agency' => Agency::find($f->agency_id),
                'lignesDossier' => \App\Services\FactureDossier::lignes($f)->reject(fn ($l) => $l['annulee'])->values(),
                'echeances' => \App\Services\Echeancier::etats($f, (float) $pay['paid']),
            ])->render();
        })->call($controleur, $groupe->fresh());
        Tenant::reset();

        foreach ([$d['reference'], $paris['reference'], $rome['reference'], 'Dakar - Paris', 'Visa France', 'Échéancier', 'Acompte', 'Solde', 'Aminata Ndiaye'] as $attendu) {
            $this->assertStringContainsString($attendu, $html);
        }
        foreach (['431 111', '43 889', 'PASSEPORT-9911', 'NOTE-INTERNE-SECRETE'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }
}
