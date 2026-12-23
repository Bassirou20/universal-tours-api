<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Le reçu ou la facture accompagne le message WhatsApp : lien public signé et PDF à joindre. */
class DocumentPartageTest extends TestCase
{
    private function agence(): array
    {
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $a = Agency::create(['name' => 'Partage ' . $p, 'slug' => 'partage-' . Str::lower(Str::random(8)), 'ref_prefix' => $p,
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $u = User::create(['agency_id' => $a->id, 'nom' => 'N', 'prenom' => 'Awa', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'partage-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        Tenant::set($a->id, false);
        $c = Client::create(['agency_id' => $a->id, 'nom' => 'Diop', 'prenom' => 'Moussa', 'telephone' => '770000002']);
        Tenant::reset();

        return [$a, $u, $c];
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    #[Test]
    public function the_receipt_link_opens_the_pdf_without_an_account(): void
    {
        [, $u, $c] = $this->agence();
        $this->actingAs($u, 'sanctum');
        $r = $this->postJson('/api/reservations', ['type' => 'billet_avion', 'client_id' => $c->id, 'passenger_is_client' => true, 'nombre_personnes' => 1,
            'montant_sous_total' => 70000, 'montant_taxes' => 10000, 'montant_total' => 80000])->assertCreated()->json();
        $f = Facture::withoutGlobalScopes()->where('reservation_id', $r['id'])->sole();
        $this->postJson("/api/factures/{$f->id}/paiements", ['montant' => 30000, 'mode_paiement' => 'especes'])->assertSuccessful();
        $p = Paiement::withoutGlobalScopes()->where('facture_id', $f->id)->sole();

        // Lien seul, puis lien + PDF (pour la fenêtre de partage du téléphone)
        $l = $this->postJson('/api/documents/liens', ['pieces' => [['type' => 'recu', 'id' => $p->id]]])->assertOk()->json('liens.0');
        $this->assertArrayNotHasKey('pdf', $l);
        $this->assertSame(30, $l['jours']);
        $avec = $this->postJson('/api/documents/liens', ['pieces' => [['type' => 'recu', 'id' => $p->id], ['type' => 'facture', 'id' => $f->id]], 'fichiers' => true])
            ->assertOk()->json('liens');
        $this->assertSame('Reçu ' . str_pad((string) $p->id, 5, '0', STR_PAD_LEFT) . ' - Moussa Diop.pdf', $avec[0]['nom']);
        $this->assertStringStartsWith('%PDF', base64_decode($avec[0]['pdf']));
        $this->assertStringStartsWith('%PDF', base64_decode($avec[1]['pdf']));

        // Le client ouvre le lien sans être connecté
        app('auth')->forgetGuards();
        $chemin = parse_url($l['url'], PHP_URL_PATH);
        $res = $this->get($chemin)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $res->getContent());

        // Lien modifié : refusé
        $this->get(substr($chemin, 0, -1) . (str_ends_with($chemin, '0') ? '1' : '0'))->assertNotFound()->assertSee("Ce lien n'est pas valable", false);
        $this->get('/api/d/r' . $p->id . '-zzzz-abc')->assertNotFound();

        // Lien expiré
        $this->travel(31)->days();
        $this->get($chemin)->assertStatus(410)->assertSee('Ce lien a expiré', false);
        $this->travelBack();

        // Paiement annulé : le lien ne donne plus de reçu, et on ne peut plus en créer
        $this->actingAs($u, 'sanctum');
        $this->postJson("/api/paiements/{$p->id}/annuler", ['motif' => 'Erreur de saisie'])->assertSuccessful();
        $this->postJson('/api/documents/liens', ['pieces' => [['type' => 'recu', 'id' => $p->id]]])->assertStatus(422);
        app('auth')->forgetGuards();
        $this->get($chemin)->assertStatus(410)->assertSee("plus disponible", false);
    }

    #[Test]
    public function an_agency_cannot_share_another_agencys_document(): void
    {
        [, $u1, $c1] = $this->agence();
        $this->actingAs($u1, 'sanctum');
        $r = $this->postJson('/api/reservations', ['type' => 'billet_avion', 'client_id' => $c1->id, 'passenger_is_client' => true, 'nombre_personnes' => 1,
            'montant_sous_total' => 70000, 'montant_taxes' => 10000, 'montant_total' => 80000])->assertCreated()->json();
        $f = Facture::withoutGlobalScopes()->where('reservation_id', $r['id'])->sole();

        [, $u2] = $this->agence();
        $this->actingAs($u2, 'sanctum');
        $this->postJson('/api/documents/liens', ['pieces' => [['type' => 'facture', 'id' => $f->id]]])->assertNotFound();
        $this->postJson('/api/documents/liens', ['pieces' => [['type' => 'inconnu', 'id' => 1]]])->assertStatus(422);
    }
}
