<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Tache;
use App\Models\TacheFichier;
use App\Models\User;
use App\Support\Coffre;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Fichiers joints aux tâches : chiffrés, rendus sous leur nom, jamais à une autre agence. */
class TacheFichierTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function membre(string $role = User::ROLE_AGENT): User
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $a = Agency::create(['name' => 'Fichiers ' . Str::random(4), 'slug' => 'fichiers-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);

        return User::create(['agency_id' => $a->id, 'nom' => 'Ndiaye', 'prenom' => 'Awa', 'role' => $role, 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password')]);
    }

    private function pdf(string $nom = 'Devis hôtel Saly.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nom, self::PDF);
    }

    #[Test]
    public function un_fichier_joint_est_chiffre_et_rendu_sous_son_nom(): void
    {
        $agent = $this->membre();
        $this->actingAs($agent, 'sanctum');
        $id = $this->postJson('/api/taches', ['titre' => 'Envoyer le devis au client'])->assertCreated()->json('id');

        $f = $this->post("/api/taches/{$id}/fichiers", ['fichier' => $this->pdf()], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('nom', 'Devis hôtel Saly.pdf')->json();

        $ligne = TacheFichier::withoutGlobalScopes()->findOrFail($f['id']);
        $this->assertSame($agent->agency_id, $ligne->agency_id);
        $brut = Storage::disk('local')->get($ligne->path);
        $this->assertStringStartsWith(Coffre::MARQUE, $brut, 'Le fichier est chiffré sur le disque');
        $this->assertStringNotContainsString('%PDF', $brut);

        $this->getJson('/api/taches')->assertOk()->assertJsonPath('data.0.fichiers.0.nom', 'Devis hôtel Saly.pdf');

        $r = $this->get("/api/taches/{$id}/fichiers/{$f['id']}")->assertOk();
        $this->assertSame(self::PDF, $r->streamedContent());
        $this->assertStringContainsString('attachment', $r->headers->get('Content-Disposition'));
        $this->assertStringContainsString(rawurlencode('Devis hôtel Saly.pdf'), $r->headers->get('Content-Disposition'));

        $this->deleteJson("/api/taches/{$id}/fichiers/{$f['id']}")->assertNoContent();
        Storage::disk('local')->assertMissing($ligne->path);
        $this->assertDatabaseMissing('tache_fichiers', ['id' => $f['id']]);
    }

    #[Test]
    public function les_formats_dangereux_trop_gros_ou_en_trop_sont_refuses(): void
    {
        $this->actingAs($this->membre(), 'sanctum');
        $id = $this->postJson('/api/taches', ['titre' => 'Préparer le voyage'])->assertCreated()->json('id');
        $envoyer = fn (UploadedFile $f) => $this->post("/api/taches/{$id}/fichiers", ['fichier' => $f], ['Accept' => 'application/json']);

        $envoyer(UploadedFile::fake()->createWithContent('outil.exe', "MZ\x90\x00" . str_repeat("\x00", 200)))->assertStatus(422)->assertJsonValidationErrors('fichier');
        // Un vrai fichier (le type se lit dans son contenu, pas dans son nom) : un script déguisé en PDF
        $chemin = tempnam(sys_get_temp_dir(), 'piege');
        file_put_contents($chemin, "<?php\necho 'non';\n");
        $envoyer(new UploadedFile($chemin, 'piege.pdf', null, null, true))->assertStatus(422)->assertJsonValidationErrors('fichier');
        @unlink($chemin);
        $envoyer(UploadedFile::fake()->create('gros.pdf', TacheFichier::TAILLE_MAX_KO + 1, 'application/pdf'))->assertStatus(422)
            ->assertJsonPath('errors.fichier.0', 'Le fichier dépasse 10 Mo.');

        for ($i = 1; $i <= TacheFichier::MAX_PAR_TACHE; $i++) {
            $envoyer($this->pdf("Pièce {$i}.pdf"))->assertCreated();
        }
        $envoyer($this->pdf('Une de trop.pdf'))->assertStatus(422)->assertJsonValidationErrors('fichier');
        $this->assertSame(TacheFichier::MAX_PAR_TACHE, TacheFichier::withoutGlobalScopes()->where('tache_id', $id)->count());
    }

    #[Test]
    public function une_autre_agence_ne_voit_ni_ne_touche_les_fichiers(): void
    {
        $this->actingAs($this->membre(), 'sanctum');
        $id = $this->postJson('/api/taches', ['titre' => 'Confirmer le vol'])->assertCreated()->json('id');
        $f = $this->post("/api/taches/{$id}/fichiers", ['fichier' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $autreTache = $this->postJson('/api/taches', ['titre' => 'Autre tâche'])->assertCreated()->json('id');

        // Un fichier se lit seulement par sa propre tâche
        $this->getJson("/api/taches/{$autreTache}/fichiers/{$f}")->assertNotFound();

        $this->actingAs($this->membre(User::ROLE_OWNER), 'sanctum');
        $this->getJson("/api/taches/{$id}/fichiers/{$f}")->assertNotFound();
        $this->deleteJson("/api/taches/{$id}/fichiers/{$f}")->assertNotFound();
        $this->post("/api/taches/{$id}/fichiers", ['fichier' => $this->pdf()], ['Accept' => 'application/json'])->assertNotFound();
        $this->assertSame(1, TacheFichier::withoutGlobalScopes()->where('tache_id', $id)->count());
        $this->assertNotNull(Tache::withoutGlobalScopes()->find($id));
    }
}
