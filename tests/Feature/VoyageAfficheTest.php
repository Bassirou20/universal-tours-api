<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\User;
use App\Models\VoyageAffiche;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Affiches jointes aux annonces : formats, réduction, limites, agences séparées. */
class VoyageAfficheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        Storage::fake('local');
        $this->actingAs($this->owner(), 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function owner(): User
    {
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $a = Agency::create(['name' => 'Affiche ' . Str::random(4), 'slug' => 'affiche-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth()]);

        return User::create(['agency_id' => $a->id, 'nom' => 'Owner', 'prenom' => 'Test', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => Str::lower(Str::random(12)) . '@test.local', 'password' => Hash::make('password')]);
    }

    private function voyage(): array
    {
        return $this->postJson('/api/voyages', ['categorie' => 'Excursion', 'nom' => 'Saloum', 'tarifs' => [['libelle' => 'Adulte', 'prix' => 1000, 'personnes' => 1]],
            'premier_depart' => ['date_depart' => now()->addDays(5)->toDateString()]])->assertCreated()->json();
    }

    private function envoyer(int $voyage, ?UploadedFile $f = null, array $o = [])
    {
        return $this->post("/api/voyages/{$voyage}/affiches", ['fichier' => $f ?? UploadedFile::fake()->image('affiche.jpg', 1080, 1350)] + $o, ['Accept' => 'application/json']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_poster_is_resized_cleaned_and_served(): void
    {
        $v = $this->voyage();
        // Contenu ajouté à la fin du fichier : il ne doit pas survivre
        $f = UploadedFile::fake()->image('Promo Saloum.png', 3000, 4000);
        file_put_contents($f->getRealPath(), '<?php echo "secret";', FILE_APPEND);
        $a = $this->envoyer($v['id'], $f)->assertCreated()->json();
        $this->assertSame([1500, 2000], [$a['largeur'], $a['hauteur']]);
        $this->assertSame('Promo Saloum', $a['nom']);
        $this->assertArrayNotHasKey('path', $a);

        $m = VoyageAffiche::withoutGlobalScopes()->find($a['id']);
        $this->assertStringNotContainsString('secret', Storage::disk('local')->get($m->path));
        $this->assertSame(480, getimagesizefromstring(Storage::disk('local')->get($m->apercu_path))[1]);
        $r = $this->get("/api/affiches/{$a['id']}/fichier")->assertOk();
        $this->assertSame('image/jpeg', $r->headers->get('content-type'));
        $this->assertSame('nosniff', $r->headers->get('x-content-type-options'));
        $this->get("/api/affiches/{$a['id']}/fichier?apercu=1")->assertOk();

        $this->assertSame($a['id'], $this->getJson("/api/voyages/{$v['id']}")->json('affiches.0.id'));
        $this->assertSame($a['id'], $this->getJson('/api/voyages')->json('data.0.affiche_id'));

        $this->deleteJson("/api/affiches/{$a['id']}")->assertOk();
        Storage::disk('local')->assertMissing([$m->path, $m->apercu_path]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function only_real_images_of_a_reasonable_size_are_accepted(): void
    {
        $v = $this->voyage();
        $this->envoyer($v['id'], UploadedFile::fake()->create('affiche.pdf', 50, 'application/pdf'))->assertStatus(422);
        $this->envoyer($v['id'], UploadedFile::fake()->createWithContent('affiche.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>'))->assertStatus(422);
        $this->envoyer($v['id'], UploadedFile::fake()->createWithContent('affiche.jpg', '<?php phpinfo();'))->assertStatus(422);
        $this->envoyer($v['id'], UploadedFile::fake()->image('petite.jpg', 100, 100))->assertStatus(422);
        $this->envoyer($v['id'], UploadedFile::fake()->image('lourde.jpg', 500, 500)->size(16000))->assertStatus(422);
        $this->assertSame([], Storage::disk('local')->allFiles());

        for ($i = 0; $i < VoyageAffiche::MAX_PAR_VOYAGE; $i++) {
            $this->envoyer($v['id'], UploadedFile::fake()->image('a.jpg', 200, 200))->assertCreated();
        }
        $this->envoyer($v['id'])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_poster_can_belong_to_one_departure_of_its_trip(): void
    {
        $v = $this->voyage();
        $autre = $this->voyage();
        $d = $v['departs'][0]['id'];
        $this->envoyer($v['id'], null, ['depart_id' => $autre['departs'][0]['id']])->assertStatus(422);
        $a = $this->envoyer($v['id'], null, ['depart_id' => $d])->assertCreated()->assertJsonPath('depart_id', $d)->json();
        $this->patchJson("/api/affiches/{$a['id']}", ['depart_id' => $autre['departs'][0]['id']])->assertStatus(422);
        $this->patchJson("/api/affiches/{$a['id']}", ['depart_id' => null])->assertOk()->assertJsonPath('depart_id', null);

        // Voyage supprimé : ses fichiers aussi
        $this->deleteJson("/api/voyages/{$v['id']}")->assertOk();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function another_agency_cannot_see_or_touch_a_poster(): void
    {
        $v = $this->voyage();
        $a = $this->envoyer($v['id'])->assertCreated()->json();
        Tenant::reset();
        $this->actingAs($this->owner(), 'sanctum');
        $this->getJson("/api/affiches/{$a['id']}/fichier")->assertNotFound();
        $this->patchJson("/api/affiches/{$a['id']}", ['depart_id' => null])->assertNotFound();
        $this->deleteJson("/api/affiches/{$a['id']}")->assertNotFound();
        $this->envoyer($v['id'])->assertNotFound();
        $this->assertNotNull(VoyageAffiche::withoutGlobalScopes()->find($a['id']));
    }
}
