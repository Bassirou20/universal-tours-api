<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\User;
use App\Support\NomDocument;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Un PDF enregistré s'appelle « Facture FAC-… - Moussa Diop.pdf », pas « 758a2fa6-… ». */
class NomDocumentTest extends TestCase
{
    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function nom(\Illuminate\Testing\TestResponse $r): ?string
    {
        return NomDocument::depuis($r->baseResponse);
    }

    #[Test]
    public function each_pdf_carries_a_clear_name(): void
    {
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $a = Agency::create(['name' => 'Noms ' . $p, 'slug' => 'noms-' . Str::lower(Str::random(8)), 'ref_prefix' => $p,
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $u = User::create(['agency_id' => $a->id, 'nom' => 'N', 'prenom' => 'Awa', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'noms-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        Tenant::set($a->id, false);
        $c = Client::create(['agency_id' => $a->id, 'nom' => 'Diop', 'prenom' => 'Moussa', 'telephone' => '770000003']);
        Tenant::reset();

        $this->actingAs($u, 'sanctum');
        $r = $this->postJson('/api/reservations', ['type' => 'billet_avion', 'client_id' => $c->id, 'passenger_is_client' => true, 'nombre_personnes' => 1,
            'montant_sous_total' => 70000, 'montant_taxes' => 10000, 'montant_total' => 80000])->assertCreated()->json();
        $f = Facture::withoutGlobalScopes()->where('reservation_id', $r['id'])->sole();
        $this->postJson("/api/factures/{$f->id}/paiements", ['montant' => 30000, 'mode_paiement' => 'especes'])->assertSuccessful();
        $pay = Paiement::withoutGlobalScopes()->where('facture_id', $f->id)->sole();

        $facture = $this->get("/api/factures/{$f->id}/pdf")->assertOk();
        $this->assertSame("Facture {$f->numero} - Moussa Diop.pdf", $this->nom($facture));
        $this->assertStringStartsWith('inline;', $facture->headers->get('Content-Disposition'));

        // Accent gardé (filename*), et une version sans accent pour les vieux navigateurs
        $recu = $this->get("/api/paiements/{$pay->id}/recu")->assertOk();
        $numero = str_pad((string) $pay->id, 5, '0', STR_PAD_LEFT);
        $this->assertSame("Reçu {$numero} - Moussa Diop.pdf", $this->nom($recu));
        $this->assertStringContainsString("filename=\"Recu {$numero} - Moussa Diop.pdf\"", $recu->headers->get('Content-Disposition'));

        $devis = $this->get("/api/reservations/{$r['id']}/devis-pdf")->assertOk();
        $this->assertSame('Devis DEV-' . str_pad((string) $r['id'], 6, '0', STR_PAD_LEFT) . ' - Moussa Diop.pdf', $this->nom($devis));
    }

    #[Test]
    public function names_never_hold_characters_windows_refuses(): void
    {
        $this->assertSame('Facture A B C - Awa Diop.pdf', NomDocument::fichier('Facture', 'A/B:C', 'Awa "Diop"'));
        $this->assertSame("Bon d'échange BON-12.pdf", NomDocument::fichier("Bon d'échange", 'BON-12', '  '));
        $this->assertSame('Document.pdf', NomDocument::fichier('', null, null));
        $this->assertLessThanOrEqual(124, mb_strlen(NomDocument::fichier('Facture', 'X', str_repeat('a', 300))));

        $rep = NomDocument::nommer(new Response('%PDF'), 'Reçu A00012 - Fatou Sène.pdf');
        $this->assertSame('Reçu A00012 - Fatou Sène.pdf', NomDocument::depuis($rep));
    }
}
