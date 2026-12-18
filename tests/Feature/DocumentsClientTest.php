<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Devis et facture remis au client : pas de TVA, un seul total, rien d'interne. */
class DocumentsClientTest extends TestCase
{
    private int $resaId;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $a = Agency::create(['name' => 'Doc', 'slug' => 'doc-' . Str::lower(Str::random(8)), 'ref_prefix' => $p, 'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $u = User::create(['agency_id' => $a->id, 'nom' => 'O', 'prenom' => 'T', 'role' => User::ROLE_OWNER, 'actif' => true, 'email' => 'doc-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        Tenant::set($a->id, false);
        $c = Client::create(['agency_id' => $a->id, 'nom' => 'Diop', 'prenom' => 'Awa']);
        Tenant::reset();
        $this->actingAs($u, 'sanctum');
        $this->resaId = $this->postJson('/api/reservations', [
            'type' => 'billet_avion', 'client_id' => $c->id, 'nombre_personnes' => 2, 'passenger_is_client' => true,
            'passengers' => [['nom' => 'Ndiaye', 'prenom' => 'Moussa', 'passport' => 'P7654321']],
            'montant_sous_total' => 300000, 'montant_taxes' => 20000, 'montant_total' => 320000,
            'notes' => 'NOTE INTERNE A NE PAS MONTRER',
            'fournisseur_nom' => 'FOURNISSEUR INTERNE',
            'flight_details' => ['ville_depart' => 'Dakar', 'ville_arrivee' => 'Paris'],
        ])->assertCreated()->json('id');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    /** Appelle l'adresse du PDF et rend en HTML la vue utilisée, avec les mêmes données. */
    private function html(string $vue, string $url): string
    {
        $donnees = null;
        View::composer($vue, function ($v) use (&$donnees) { $donnees ??= $v->getData(); });
        $this->get($url)->assertOk();
        $this->assertNotNull($donnees, "La vue {$vue} n'a pas été utilisée.");

        return view($vue, $donnees)->render();
    }

    private function verifier(string $html): void
    {
        $texte = html_entity_decode(strip_tags(preg_replace('#<style.*?</style>#s', '', $html)));
        $trouves = [];
        // Prix d'achat (300 000) et frais (20 000) : jamais montrés ; le total (320 000) l'est
        foreach (['TVA', 'TTC', '\bHT\b', 'Taxes', 'P7654321', 'NOTE INTERNE', 'FOURNISSEUR INTERNE', '(?<![0-9])300 000', '(?<![0-9])20 000'] as $interdit) {
            if (preg_match('/' . $interdit . '/iu', $texte, $m, PREG_OFFSET_CAPTURE)) {
                $trouves[] = $interdit . ' … ' . trim(preg_replace('/\s+/', ' ', substr($texte, max(0, $m[0][1] - 40), 90)));
            }
        }
        $this->assertSame([], $trouves, 'Ces éléments ne doivent pas figurer sur un document client.');
        $this->assertStringContainsString('320 000', $html, 'Le total figure sur le document.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_quote_shows_one_total_without_vat_or_internal_details(): void
    {
        $this->verifier($this->html('devis', "/api/reservations/{$this->resaId}/devis-pdf"));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_invoice_shows_one_total_without_vat_or_internal_details(): void
    {
        $f = Facture::withoutGlobalScopes()->where('reservation_id', $this->resaId)->firstOrFail();
        $this->verifier($this->html('pdf.facture', "/api/factures/{$f->id}/pdf"));
        // Sans frais d'agence, l'ancienne facture ajoutait « Exonéré de TVA »
        $f->forceFill(['montant_taxes' => 0])->saveQuietly();
        $this->assertStringNotContainsString('TVA', $this->html('pdf.facture', "/api/factures/{$f->id}/pdf"));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_invoice_lists_each_traveller_and_writes_the_amount_in_words(): void
    {
        $f = Facture::withoutGlobalScopes()->where('reservation_id', $this->resaId)->firstOrFail();
        $texte = html_entity_decode(preg_replace('/\s+/', ' ', strip_tags(preg_replace('#<style.*?</style>#s', '', $this->html('pdf.facture', "/api/factures/{$f->id}/pdf")))));
        // Deux voyageurs au même prix : une ligne chacun, comme sur la proforma de l'agence
        $this->assertSame(2, substr_count($texte, '160 000 1 160 000'), $texte);
        foreach (['- Moussa NDIAYE', 'Billet d’avion Dakar – Paris', 'trois cent vingt mille francs CFA', 'Code client : C', 'NET À PAYER'] as $attendu) {
            $this->assertStringContainsString($attendu, str_replace("'", '’', $texte));
        }
    }
}
