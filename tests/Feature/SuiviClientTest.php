<?php

namespace Tests\Feature;

use App\Mail\LienSuiviMail;
use App\Models\Agency;
use App\Models\Client;
use App\Models\DocumentSuivi;
use App\Models\EvisaDocument;
use App\Models\LienSuivi;
use App\Models\Notification;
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
 * Lien de suivi client : accès sans compte à UN dossier, confidentialité,
 * justificatifs de paiement et pièces de visa, isolation entre agences.
 */
class SuiviClientTest extends TestCase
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
        [$this->agence, $this->owner, $this->client] = $this->agence();
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(): array
    {
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $a = Agency::create([
            'name' => 'Suivi ' . Str::random(4), 'slug' => 'suivi-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
            'phone' => '+221 77 111 22 33', 'paiement_mobile' => '77 111 22 33',
        ]);
        $u = User::create([
            'agency_id' => $a->id, 'nom' => 'Owner', 'prenom' => 'Test', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'suivi-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
        Tenant::set($a->id, false);
        $c = Client::create(['agency_id' => $a->id, 'nom' => 'Ndiaye', 'prenom' => 'Aminata', 'telephone' => '771234567', 'email' => Str::lower(Str::random(8)) . '@client.test']);
        Tenant::reset();

        return [$a, $u, $c];
    }

    private function billet(array $o = []): array
    {
        return $this->postJson('/api/reservations', array_merge([
            'type' => 'billet_avion', 'client_id' => $this->client->id, 'passenger_is_client' => true,
            'montant_sous_total' => 431111, 'montant_taxes' => 43889, 'montant_total' => 475000, 'notes' => 'NOTE-INTERNE-SECRETE', 'fournisseur_nom' => 'FOURNISSEUR-SECRET',
            'flight_details' => ['ville_depart' => 'Dakar', 'ville_arrivee' => 'Paris', 'date_depart' => now()->addDays(20)->toDateString(), 'compagnie' => 'Air Test', 'pnr' => 'P' . Str::upper(Str::random(5))],
        ], $o))->assertCreated()->json();
    }

    private function visa(): array
    {
        return $this->postJson('/api/demandes-visa', [
            'client_id' => $this->client->id, 'pays_destination' => 'France', 'type_visa' => 'tourisme', 'date_voyage' => now()->addMonths(2)->toDateString(),
            'frais_consulaires' => 60000, 'frais_service' => 30000, 'notes' => 'NOTE-INTERNE-SECRETE', 'fournisseur_nom' => 'CENTRE-VISA-SECRET',
            'demandeurs' => [
                ['nom' => 'Diop', 'prenom' => 'Moussa', 'passeport_numero' => 'PASSEPORT-9911'],
                ['nom' => 'Diop', 'prenom' => 'Awa'],
            ],
        ])->assertCreated()->json();
    }

    private function lien(string $type, int $id, bool $nouveau = false): string
    {
        $token = $this->postJson("/api/dossiers/{$type}/{$id}/suivi/lien", ['nouveau' => $nouveau])->assertCreated()->json('lien.token');
        $this->assertSame(43, strlen($token));

        return $token;
    }

    /** Le client n'a ni compte ni session. */
    private function enClient(): void
    {
        Auth::forgetGuards();
        Tenant::reset();
    }

    private function enAgent(?User $u = null): void
    {
        $this->actingAs($u ?? $this->owner, 'sanctum');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_client_sees_the_file_without_an_account_and_nothing_confidential(): void
    {
        $r = $this->billet();
        $this->postJson("/api/reservations/{$r['id']}/encaisser", ['montant' => 200000, 'mode_paiement' => 'wave'])->assertSuccessful();
        $token = $this->lien('reservation', $r['id']);
        $this->assertSame($token, $this->lien('reservation', $r['id']), 'Redemander le lien rend le même.');

        $this->enClient();
        $res = $this->getJson("/api/suivi/{$token}")->assertOk()
            ->assertJsonPath('titre', 'Dakar – Paris')->assertJsonPath('reference', $r['reference'])
            ->assertJsonPath('etapes.courante', 2)->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertJsonPath('nature', "Billet d'avion")->assertJsonPath('depart', now()->addDays(20)->toDateString());
        $this->assertEquals(275000, $res->json('reglement.reste'));
        $this->assertSame('77 111 22 33', $res->json('agence.moyens.0.valeur'));

        $brut = $res->getContent();
        foreach (['431111', '43889', 'NOTE-INTERNE-SECRETE', 'FOURNISSEUR-SECRET', 'fournisseur_nom', 'fournisseur_id', $this->client->email, 'montant_taxes', 'montant_sous_total'] as $secret) {
            $this->assertStringNotContainsString($secret, $brut, "« {$secret} » ne doit jamais sortir.");
        }

        // Le PDF client ne décompose pas le prix
        $facture = collect($res->json('documents'))->firstWhere('kind', 'facture');
        $this->get("/api/suivi/{$token}/factures/{$facture['id']}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get("/api/suivi/{$token}/paiements/{$res->json('paiements.0.id')}/recu")->assertOk()->assertHeader('content-type', 'application/pdf');

        $lien = LienSuivi::withoutGlobalScopes()->where('reservation_id', $r['id'])->first();
        $this->assertSame(1, $lien->ouvertures);
        $this->getJson("/api/suivi/{$token}?apercu=1")->assertOk();
        $this->assertSame(1, $lien->fresh()->ouvertures, "L'aperçu de l'agence ne compte pas.");
        $this->assertStringNotContainsString($token, json_encode($lien->getAttributes()), 'Le secret est chiffré en base.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_client_invoice_hides_purchase_price_fees_and_passport(): void
    {
        $v = $this->visa();
        $facture = \App\Models\Facture::withoutGlobalScopes()->with(['demandeVisa.client', 'demandeVisa.demandeurs', 'paiements'])->where('demande_visa_id', $v['id'])->first();
        // Un seul PDF, pour l'agence comme pour le client : il ne montre jamais le prix d'achat
        $vue = fn ($facture) => view('pdf.facture', ['facture' => $facture, 'pay' => null, 'logoPath' => null, 'agency' => $this->agence])->render();
        $this->assertStringNotContainsString('PASSEPORT-9911', $vue($facture));

        $r = $this->billet();
        $this->postJson("/api/reservations/{$r['id']}/encaisser", ['montant' => 1000, 'mode_paiement' => 'wave']);
        $facture = \App\Models\Facture::withoutGlobalScopes()->with(['reservation.client', 'reservation.participants', 'paiements'])->where('reservation_id', $r['id'])->first();
        $html = $vue($facture);
        $this->assertStringNotContainsString('431 111', $html);
        $this->assertStringNotContainsString('43 889', $html);
        $this->assertStringContainsString('475 000', $html);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_link_can_be_replaced_disabled_and_expires(): void
    {
        $r = $this->billet();
        $ancien = $this->lien('reservation', $r['id']);
        $nouveau = $this->lien('reservation', $r['id'], true);

        $this->enClient();
        $this->getJson("/api/suivi/{$ancien}")->assertStatus(410)->assertJsonPath('code', 'expire')->assertJsonPath('agence.nom', $this->agence->name);
        $this->getJson("/api/suivi/{$nouveau}")->assertOk();
        $this->getJson('/api/suivi/' . Str::random(43))->assertNotFound();
        $this->getJson('/api/suivi/abc')->assertNotFound();

        // Un mois après le voyage (départ dans 20 jours)
        $this->travelTo(now()->addDays(45));
        $this->getJson("/api/suivi/{$nouveau}")->assertOk();
        $this->travelTo(now()->addDays(15));
        $this->getJson("/api/suivi/{$nouveau}")->assertStatus(410);
        $this->travelBack();

        $this->enAgent();
        $this->deleteJson("/api/dossiers/reservation/{$r['id']}/suivi/lien")->assertOk()->assertJsonPath('lien', null);
        $this->enClient();
        $this->getJson("/api/suivi/{$nouveau}")->assertStatus(410);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_link_stops_while_the_agency_is_not_on_pro_and_comes_back_with_it(): void
    {
        $r = $this->billet();
        $token = $this->lien('reservation', $r['id']);

        // L'agence repasse en Basic : le client voit « plus actif » avec le contact de l'agence,
        // sans rien du dossier, et ne peut plus rien envoyer.
        $this->agence->update(['plan' => Agency::PLAN_STANDARD]);
        $this->enClient();
        $this->getJson("/api/suivi/{$token}")->assertStatus(410)->assertJsonPath('code', 'expire')
            ->assertJsonPath('agence.nom', $this->agence->name)->assertJsonMissingPath('reglement');
        $this->post("/api/suivi/{$token}/justificatifs", ['file' => UploadedFile::fake()->image('w.png')], ['Accept' => 'application/json'])->assertStatus(410);

        // Côté agence, l'écran du lien est fermé.
        $this->enAgent();
        $this->getJson("/api/dossiers/reservation/{$r['id']}/suivi")->assertStatus(403)->assertJsonPath('code', 'feature_not_in_plan');

        // De retour en Pro, le même lien remarche : rien n'a été effacé.
        $this->agence->update(['plan' => Agency::PLAN_PRO]);
        $this->enClient();
        $this->getJson("/api/suivi/{$token}")->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_payment_proof_is_verified_by_the_agency_before_anything_is_recorded(): void
    {
        $r = $this->billet();
        $token = $this->lien('reservation', $r['id']);

        $this->enClient();
        $this->postJson("/api/suivi/{$token}/justificatifs", ['file' => UploadedFile::fake()->create('virus.exe', 20), 'montant' => 475000])->assertStatus(422);
        $this->postJson("/api/suivi/{$token}/justificatifs", ['file' => UploadedFile::fake()->create('gros.pdf', 11000, 'application/pdf')])->assertStatus(422);
        $this->post("/api/suivi/{$token}/justificatifs", ['file' => UploadedFile::fake()->image('wave.jpg'), 'montant' => 475000], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('justificatifs.0.statut', 'en_verification');

        $payes = fn () => Paiement::withoutGlobalScopes()->where('agency_id', $this->agence->id)->count();
        $this->assertSame(0, $payes(), 'Rien n’est encaissé automatiquement.');
        $this->assertTrue(Notification::withoutGlobalScopes()->where('user_id', $this->owner->id)->where('type', 'client_justificatif')->exists());

        $doc = DocumentSuivi::withoutGlobalScopes()->where('reservation_id', $r['id'])->first();
        // Le client ne peut pas relire les justificatifs par la route des documents
        $this->getJson("/api/suivi/{$token}/documents/{$doc->id}")->assertNotFound();

        $this->enAgent();
        $this->postJson("/api/suivi-documents/{$doc->id}/refuser", [])->assertStatus(422);
        $this->postJson("/api/suivi-documents/{$doc->id}/valider", ['montant' => 475000, 'mode_paiement' => 'avoir'])->assertStatus(422);
        $this->postJson("/api/suivi-documents/{$doc->id}/valider", ['montant' => 475000, 'mode_paiement' => 'wave'])
            ->assertOk()->assertJsonPath('justificatifs.0.statut', 'valide');
        $this->postJson("/api/suivi-documents/{$doc->id}/valider", ['montant' => 475000, 'mode_paiement' => 'wave'])->assertStatus(422);
        $this->assertSame(1, $payes(), 'Un justificatif ne s’encaisse qu’une fois.');

        $this->enClient();
        $this->assertEquals(0, $this->getJson("/api/suivi/{$token}")->json('reglement.reste'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_refused_proof_shows_its_reason_to_the_client(): void
    {
        $r = $this->billet();
        $token = $this->lien('reservation', $r['id']);
        $this->enClient();
        $this->post("/api/suivi/{$token}/justificatifs", ['file' => UploadedFile::fake()->image('w.png')], ['Accept' => 'application/json'])->assertCreated();
        $doc = DocumentSuivi::withoutGlobalScopes()->where('reservation_id', $r['id'])->first();
        $this->enAgent();
        $this->postJson("/api/suivi-documents/{$doc->id}/refuser", ['motif' => 'Paiement non reçu'])->assertOk();
        $this->enClient();
        $this->getJson("/api/suivi/{$token}")->assertJsonPath('justificatifs.0.statut', 'refuse')->assertJsonPath('justificatifs.0.motif', 'Paiement non reçu');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_client_uploads_visa_documents_to_the_right_applicant(): void
    {
        $v = $this->visa();
        [$moussa, $awa] = $v['demandeurs'];
        $token = $this->lien('visa', $v['id']);

        $this->enClient();
        $vu = $this->getJson("/api/suivi/{$token}")->assertOk()->assertJsonPath('pieces.total', 8)->assertJsonPath('pieces.recues', 0)->assertJsonPath('pieces.ouvert', true);
        $this->assertStringNotContainsString('PASSEPORT-9911', $vu->getContent());
        $this->assertStringNotContainsString('CENTRE-VISA-SECRET', $vu->getContent());
        $this->assertStringNotContainsString('NOTE-INTERNE-SECRETE', $vu->getContent());

        $envoi = fn (array $p) => $this->post("/api/suivi/{$token}/pieces", $p + ['file' => UploadedFile::fake()->image('p.jpg')], ['Accept' => 'application/json']);
        $envoi(['type' => 'photo_identite', 'demandeur_id' => $awa['id']])->assertCreated()
            ->assertJsonPath('pieces.demandeurs.1.pieces.1.etat', 'verification')->assertJsonPath('pieces.demandeurs.0.pieces.1.etat', 'manquante');
        $envoi(['type' => 'photo_identite', 'demandeur_id' => 999999999])->assertStatus(422);
        $envoi(['type' => 'autre', 'demandeur_id' => $awa['id']])->assertStatus(422);
        $envoi(['type' => 'passeport', 'demandeur_id' => $moussa['id']])->assertCreated();
        $this->assertSame(1, Notification::withoutGlobalScopes()->where('user_id', $this->owner->id)->where('type', 'client_piece')->whereNull('read_at')->count(), 'Une seule notification par dossier.');

        $doc = EvisaDocument::withoutGlobalScopes()->where('demandeur_id', $awa['id'])->first();
        $this->assertTrue($doc->depose_par_client);
        $this->enAgent();
        $this->patchJson("/api/evisa-documents/{$doc->id}", ['statut' => 'rejete', 'motif_rejet' => 'Fond non blanc', 'notes' => 'interne'])->assertOk();

        $this->enClient();
        $res = $this->getJson("/api/suivi/{$token}")->assertJsonPath('pieces.demandeurs.1.pieces.1.etat', 'refusee')->assertJsonPath('pieces.demandeurs.1.pieces.1.motif', 'Fond non blanc');
        $this->assertStringNotContainsString('interne', $res->getContent());
        $envoi(['type' => 'photo_identite', 'demandeur_id' => $awa['id']])->assertCreated()->assertJsonPath('pieces.demandeurs.1.pieces.1.etat', 'verification');

        // Pièce acceptée : plus de renvoi ; dossier déposé : plus d'envoi
        $doc2 = EvisaDocument::withoutGlobalScopes()->where('demandeur_id', $awa['id'])->latest('id')->first();
        $this->enAgent();
        $this->patchJson("/api/evisa-documents/{$doc2->id}", ['statut' => 'valide'])->assertOk();
        $this->enClient();
        $envoi(['type' => 'photo_identite', 'demandeur_id' => $awa['id']])->assertStatus(422);
        $this->enAgent();
        $this->patchJson("/api/demandes-visa/{$v['id']}/statut", ['statut' => 'depose'])->assertOk();
        $this->enClient();
        $envoi(['type' => 'formulaire', 'demandeur_id' => $awa['id']])->assertStatus(422);
        $this->getJson("/api/suivi/{$token}")->assertJsonPath('etapes.courante', 2)->assertJsonPath('pieces.ouvert', false);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_visa_proof_can_be_validated(): void
    {
        $v = $this->visa();
        $token = $this->lien('visa', $v['id']);
        $this->enClient();
        $this->post("/api/suivi/{$token}/justificatifs", ['file' => UploadedFile::fake()->image('w.png'), 'montant' => 180000], ['Accept' => 'application/json'])->assertCreated();
        $doc = DocumentSuivi::withoutGlobalScopes()->where('demande_visa_id', $v['id'])->first();
        $this->enAgent();
        $this->assertEquals(0, $this->postJson("/api/suivi-documents/{$doc->id}/valider", ['montant' => 180000, 'mode_paiement' => 'orange_money'])->assertOk()->json('reglement.reste'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function shared_documents_and_files_stay_inside_the_file_and_the_agency(): void
    {
        $r1 = $this->billet();
        $r2 = $this->billet();
        $t1 = $this->lien('reservation', $r1['id']);
        $t2 = $this->lien('reservation', $r2['id']);
        $this->post("/api/dossiers/reservation/{$r1['id']}/suivi/documents", ['file' => UploadedFile::fake()->create('billet.pdf', 50, 'application/pdf'), 'categorie' => 'billet'], ['Accept' => 'application/json'])->assertCreated();
        $doc = DocumentSuivi::withoutGlobalScopes()->where('reservation_id', $r1['id'])->first();
        $this->postJson("/api/reservations/{$r1['id']}/encaisser", ['montant' => 5000, 'mode_paiement' => 'wave']);
        $paiement = Paiement::withoutGlobalScopes()->where('agency_id', $this->agence->id)->first();

        $this->enClient();
        $this->getJson("/api/suivi/{$t1}")->assertJsonPath('etapes.libelle', 'Billet émis')->assertJsonPath('etapes.courante', 3);
        $this->get("/api/suivi/{$t1}/documents/{$doc->id}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        // Le lien d'un autre dossier n'ouvre ni le document, ni la facture, ni le reçu
        $this->getJson("/api/suivi/{$t2}/documents/{$doc->id}")->assertNotFound();
        $this->getJson("/api/suivi/{$t2}/factures/{$paiement->facture_id}/pdf")->assertNotFound();
        $this->getJson("/api/suivi/{$t2}/paiements/{$paiement->id}/recu")->assertNotFound();

        // Une autre agence ne voit rien
        [, $autre] = $this->agence();
        $this->enAgent($autre);
        $this->getJson("/api/dossiers/reservation/{$r1['id']}/suivi")->assertNotFound();
        $this->postJson("/api/dossiers/reservation/{$r1['id']}/suivi/lien")->assertNotFound();
        $this->getJson("/api/suivi-documents/{$doc->id}/download")->assertNotFound();
        $this->deleteJson("/api/suivi-documents/{$doc->id}")->assertNotFound();

        // Les pages de l'agence exigent une connexion
        $this->enClient();
        $this->getJson("/api/dossiers/reservation/{$r1['id']}/suivi")->assertUnauthorized();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function cancelled_suspended_and_read_only_cases(): void
    {
        $r = $this->billet();
        $token = $this->lien('reservation', $r['id']);
        $envoi = fn () => $this->post("/api/suivi/{$token}/justificatifs", ['file' => UploadedFile::fake()->image('w.png')], ['Accept' => 'application/json']);

        // Abonnement échu : consultation possible, envoi refusé
        $this->agence->update(['next_billing_at' => now()->subDays(60)]);
        $this->enClient();
        $this->getJson("/api/suivi/{$token}")->assertOk()->assertJsonPath('peut_envoyer', false);
        $envoi()->assertStatus(422);
        $this->agence->update(['next_billing_at' => now()->addMonth()]);

        // Agence suspendue : page indisponible
        $this->agence->update(['status' => Agency::STATUS_SUSPENDED]);
        $this->getJson("/api/suivi/{$token}")->assertStatus(410)->assertJsonPath('code', 'indisponible');
        $this->agence->update(['status' => Agency::STATUS_ACTIVE]);

        // Dossier annulé : plus rien à régler ni à envoyer
        $this->enAgent();
        $this->postJson("/api/reservations/{$r['id']}/annuler")->assertSuccessful();
        $this->enClient();
        $res = $this->getJson("/api/suivi/{$token}")->assertOk()->assertJsonPath('annule', true);
        $this->assertEquals(0, $res->json('reglement.reste'));
        $envoi()->assertStatus(422);

        // Dossier supprimé
        $this->enAgent();
        $this->deleteJson("/api/reservations/{$r['id']}")->assertSuccessful();
        $this->enClient();
        $this->getJson("/api/suivi/{$token}")->assertStatus(410);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_link_can_be_emailed_and_marked_as_sent(): void
    {
        $r = $this->billet();
        $this->postJson("/api/dossiers/reservation/{$r['id']}/suivi/lien/email")->assertStatus(422);
        $token = $this->lien('reservation', $r['id']);
        $this->postJson("/api/dossiers/reservation/{$r['id']}/suivi/lien/email")->assertOk()->assertJsonPath('lien.envoye_par_canal', 'email');
        Mail::assertSent(LienSuiviMail::class, fn ($m) => $m->hasTo($this->client->email) && str_ends_with($m->url, "/suivi/{$token}"));
        $this->postJson("/api/dossiers/reservation/{$r['id']}/suivi/lien/envoye", ['canal' => 'whatsapp'])->assertOk()->assertJsonPath('lien.envoye_par_canal', 'whatsapp');
        $this->assertNotEmpty((new LienSuiviMail($this->agence, 'Aminata', 'REF', 'https://x.test/suivi/t'))->render());
    }
}
