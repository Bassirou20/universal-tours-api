<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Une vieille facture restée sans les frais de l'agence reprend le total de sa vente. */
class AlignerFacturesTest extends TestCase
{
    private Agency $a;
    private User $owner;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $p = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $p)->exists());
        $this->a = Agency::create(['name' => 'Aligner ' . $p, 'slug' => 'aligner-' . Str::lower(Str::random(8)), 'ref_prefix' => $p,
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);
        $this->owner = User::create(['agency_id' => $this->a->id, 'nom' => 'N', 'prenom' => 'Awa', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'aligner-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password')]);
        Tenant::set($this->a->id, false);
        $this->client = Client::create(['agency_id' => $this->a->id, 'nom' => 'Diop', 'prenom' => 'Moussa', 'telephone' => '770000002']);
        Tenant::reset();
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    #[Test]
    public function an_old_invoice_without_the_agency_fees_gets_the_full_sale_total(): void
    {
        // Vente : 46 500 d'achat + 50 000 de frais = 96 500 pour le client
        $r = $this->postJson('/api/reservations', ['type' => 'billet_avion', 'client_id' => $this->client->id, 'passenger_is_client' => true, 'nombre_personnes' => 1,
            'montant_sous_total' => 46500, 'montant_taxes' => 50000, 'montant_total' => 96500])->assertCreated()->json();
        $f = Facture::withoutGlobalScopes()->where('reservation_id', $r['id'])->sole();
        $this->assertEquals(96500, (float) $f->montant_total, 'Une vente faite aujourd\'hui facture bien les frais.');

        // Comme un vieil import : les frais lus « 50 » au lieu de 50 000, et le client a payé ce montant
        DB::table('factures')->where('id', $f->id)->update(['montant_total' => 46550, 'montant_sous_total' => 46500, 'montant_taxes' => 50]);
        $this->postJson("/api/factures/{$f->id}/paiements", ['montant' => 46550, 'mode_paiement' => 'especes'])->assertSuccessful();
        $this->assertSame('paye_totalement', $f->fresh()->statut, 'La vente paraît payée alors que les frais manquent.');

        // --sans-reste : ici la correction crée un reste, donc rien n'est corrigé
        Artisan::call('factures:aligner', ['--agency' => $this->a->id, '--sans-reste' => true, '--ecrire' => true]);
        $this->assertEquals(46550, (float) $f->fresh()->montant_total);
        // Une autre vente, pas citée dans --ref : pas touchée
        Artisan::call('factures:aligner', ['--agency' => $this->a->id, '--ref' => 'AUTRE-REF', '--ecrire' => true]);
        $this->assertEquals(46550, (float) $f->fresh()->montant_total);

        // Sans --ecrire : rien ne change
        Artisan::call('factures:aligner', ['--agency' => $this->a->id]);
        $this->assertStringContainsString('46 550 → 96 500', Artisan::output());
        $this->assertEquals(46550, (float) $f->fresh()->montant_total);

        Artisan::call('factures:aligner', ['--agency' => $this->a->id, '--ref' => $r['reference'], '--ecrire' => true]);
        $f->refresh();
        $this->assertEquals(96500, (float) $f->montant_total);
        $this->assertEquals(50000, (float) $f->montant_taxes);
        $this->assertSame('paye_partiellement', $f->statut, 'Il reste les frais de l\'agence à encaisser.');
        // Le paiement reçu n'a pas bougé ; le reste à payer est celui des frais
        $this->assertEquals(46550, (float) DB::table('paiements')->where('facture_id', $f->id)->where('statut', 'recu')->sum('montant'));
        $this->postJson("/api/factures/{$f->id}/paiements", ['montant' => 49951, 'mode_paiement' => 'especes'])->assertStatus(422);
        $this->postJson("/api/factures/{$f->id}/paiements", ['montant' => 49950, 'mode_paiement' => 'especes'])->assertSuccessful();
        $this->assertSame('paye_totalement', $f->fresh()->statut);

        // Une seconde fois : plus rien à corriger
        Artisan::call('factures:aligner', ['--agency' => $this->a->id]);
        $this->assertStringContainsString('0 facture(s) à corriger', Artisan::output());

        // Une facture plus haute que sa vente n'est jamais baissée : elle est seulement signalée
        DB::table('factures')->where('id', $f->id)->update(['montant_total' => 100000]);
        Artisan::call('factures:aligner', ['--agency' => $this->a->id, '--ecrire' => true]);
        $this->assertStringContainsString('1 facture(s) plus haute(s)', Artisan::output());
        $this->assertEquals(100000, (float) $f->fresh()->montant_total);
    }
}
