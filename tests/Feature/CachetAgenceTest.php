<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Cachet et signature de l'agence : photo sur feuille blanche, papier rendu
 * transparent, fichier privé, posé sur les PDF.
 */
class CachetAgenceTest extends TestCase
{
    private User $owner;
    private Agency $agency;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Storage::fake('local');

        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        $this->agency = Agency::create([
            'name'            => 'Cachet ' . Str::random(4),
            'slug'            => 'cachet-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $prefix,
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);
        $this->owner = $this->utilisateur(User::ROLE_OWNER);
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function utilisateur(string $role): User
    {
        return User::create([
            'agency_id' => $this->agency->id,
            'nom'       => 'Test',
            'prenom'    => ucfirst($role),
            'email'     => $role . '-' . Str::lower(Str::random(10)) . '@test.local',
            'password'  => Hash::make('password'),
            'role'      => $role,
            'actif'     => true,
        ]);
    }

    /** Fausse photo : papier gris clair, cachet bleu au centre. */
    private function photo(bool $avecCachet = true): UploadedFile
    {
        $img = imagecreatetruecolor(1200, 900);
        imagefill($img, 0, 0, imagecolorallocate($img, 228, 228, 224));
        if ($avecCachet) {
            imagefilledrectangle($img, 450, 300, 750, 600, imagecolorallocate($img, 40, 60, 170));
        }
        ob_start();
        imagejpeg($img, null, 90);
        $jpeg = ob_get_clean();

        return UploadedFile::fake()->createWithContent('cachet.jpg', $jpeg);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function le_papier_devient_transparent_et_le_fichier_reste_prive(): void
    {
        $this->post('/api/agency/me/cachet', ['cachet' => $this->photo()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('has_cachet', true);

        $agence = $this->agency->fresh();
        $this->assertStringStartsWith('agency-cachets/', $agence->cachet_path);
        Storage::disk('local')->assertExists($agence->cachet_path);
        // Rien dans le dossier public
        $this->assertStringNotContainsString('/public/', $agence->cachetFilePath());

        // PNG transparent, recadré autour du cachet (300 px de cachet sur 1200, réduit à 700 de large)
        $png = imagecreatefromstring(Storage::disk('local')->get($agence->cachet_path));
        $this->assertSame(127, (imagecolorat($png, 0, 0) >> 24) & 0x7F, 'Le coin (papier) doit être transparent');
        $centre = imagecolorat($png, intdiv(imagesx($png), 2), intdiv(imagesy($png), 2));
        $this->assertSame(0, ($centre >> 24) & 0x7F, 'Le cachet doit rester opaque');
        $this->assertLessThan(240, imagesx($png));

        // La fiche de l'agence dit qu'il existe, sans donner le chemin
        $this->getJson('/api/agency/me')->assertOk()
            ->assertJsonPath('has_cachet', true)
            ->assertJsonMissingPath('cachet_path');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function l_apercu_est_reserve_aux_administrateurs(): void
    {
        $this->get('/api/agency/me/cachet')->assertNotFound();
        $this->post('/api/agency/me/cachet', ['cachet' => $this->photo()], ['Accept' => 'application/json'])->assertOk();

        $this->get('/api/agency/me/cachet')->assertOk()->assertHeader('content-type', 'image/png');

        $this->actingAs($this->utilisateur(User::ROLE_AGENT), 'sanctum');
        $this->get('/api/agency/me/cachet', ['Accept' => 'application/json'])->assertForbidden();
        $this->post('/api/agency/me/cachet', ['cachet' => $this->photo()], ['Accept' => 'application/json'])->assertForbidden();
        $this->deleteJson('/api/agency/me/cachet')->assertForbidden();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function une_feuille_blanche_ou_un_faux_fichier_sont_refuses(): void
    {
        $this->post('/api/agency/me/cachet', ['cachet' => $this->photo(false)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('cachet');

        $faux = UploadedFile::fake()->createWithContent('cachet.png', 'pas une image');
        $this->post('/api/agency/me/cachet', ['cachet' => $faux], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('cachet');

        $this->assertNull($this->agency->fresh()->cachet_path);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function changer_puis_retirer_le_cachet_efface_les_anciens_fichiers(): void
    {
        $this->post('/api/agency/me/cachet', ['cachet' => $this->photo()], ['Accept' => 'application/json'])->assertOk();
        $premier = $this->agency->fresh()->cachet_path;

        $this->post('/api/agency/me/cachet', ['cachet' => $this->photo()], ['Accept' => 'application/json'])->assertOk();
        $second = $this->agency->fresh()->cachet_path;
        $this->assertNotSame($premier, $second);
        Storage::disk('local')->assertMissing($premier);

        $this->deleteJson('/api/agency/me/cachet')->assertOk()->assertJsonPath('has_cachet', false);
        Storage::disk('local')->assertMissing($second);
        $this->assertNull($this->agency->fresh()->cachet_path);
        $this->getJson('/api/agency/me')->assertJsonPath('has_cachet', false);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function le_cachet_apparait_sur_les_pdf(): void
    {
        Tenant::set($this->agency->id, false);
        $client = Client::create(['nom' => 'Client Cachet', 'telephone' => '+221770000001']);
        Tenant::reset();

        $id = $this->postJson('/api/cotations', [
            'titre' => 'Séjour test', 'client_id' => $client->id, 'pax_payants' => 2, 'gratuites' => 0,
            'marge_pct' => 10, 'commission_pct' => 0, 'frais_dossier' => 0, 'imprevus' => 0, 'arrondi' => 0,
            'lignes' => [['categorie' => 'Hébergement', 'prestation' => 'Hôtel', 'cout_unitaire' => 50000, 'type' => 'variable']],
        ])->assertCreated()->json('id');
        $cotation = \App\Models\Cotation::withoutGlobalScopes()->findOrFail($id);
        $rendre = fn () => view('pdf.cotation', [
            'cotation' => $cotation, 'calcul' => $cotation->calcul(), 'agency' => $this->agency->fresh(), 'logoPath' => null,
        ])->render();

        $recu = fn () => view('pdf.recu', \App\Support\RecuPdf::variables($this->agency->fresh(), [
            'titre' => 'AVIS DE RECETTE', 'numero' => 'T-1', 'modes' => [], 'montant' => 50000, 'pieces' => [], 'client' => ['Reçu de', 'Client Cachet'],
            'objet' => ['En règlement de', 'Séjour'], 'a_signer' => false, 'encaisseur' => null, 'date' => '19/12/2026', 'colonnes' => [],
        ]))->render();

        // Sans cachet : la case vide habituelle, et aucun cachet dessiné sur le reçu
        $this->assertStringContainsString('Signature &amp; cachet', $rendre());
        $this->assertStringNotContainsString('class="cachet"', $recu());

        $this->post('/api/agency/me/cachet', ['cachet' => $this->photo()], ['Accept' => 'application/json'])->assertOk();
        $html = $rendre();
        $this->assertStringContainsString($this->agency->fresh()->cachetFilePath(), $html);
        $this->assertStringNotContainsString('Signature &amp; cachet', $html);
        $this->assertStringContainsString('<div class="cachet"><img src="' . $this->agency->fresh()->cachetFilePath(), $recu());

        // Le PDF complet se fabrique avec l'image
        $this->get("/api/cotations/{$id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
    }
}
