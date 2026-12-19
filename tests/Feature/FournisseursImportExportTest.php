<?php

namespace Tests\Feature;

use App\Imports\FournisseursImport;
use App\Models\Agency;
use App\Models\Client;
use App\Models\DemandeVisa;
use App\Models\Fournisseur;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Fournisseurs : export Excel, modèle, import sans doublon ni écrasement, ouverts à tous les
 * membres ; et le fournisseur d'une demande de visa, jamais montré au client.
 */
class FournisseursImportExportTest extends TestCase
{
    private Agency $agence;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        $this->agence = $this->agence();
        $this->agent = $this->membre($this->agence);
        $this->actingAs($this->agent, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function agence(): Agency
    {
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        return Agency::create([
            'name' => 'Fourn ' . Str::random(4), 'slug' => 'fourn-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_PRO, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
    }

    private function membre(Agency $a): User
    {
        return User::create([
            'agency_id' => $a->id, 'nom' => 'Agent', 'prenom' => 'Test', 'role' => User::ROLE_AGENT, 'actif' => true, 'email_verified_at' => now(),
            'email' => 'fourn-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
    }

    /** Écrit un vrai classeur et l'envoie. */
    private function importer(array $lignes, array $feuille2 = [])
    {
        $c = new Spreadsheet();
        $c->getActiveSheet()->fromArray($lignes, null, 'A1', true);
        if ($feuille2) {
            $c->createSheet()->fromArray($feuille2, null, 'A1', true);
        }
        $chemin = tempnam(sys_get_temp_dir(), 'fourn') . '.xlsx';
        (new Xlsx($c))->save($chemin);

        return $this->post('/api/fournisseurs/import', ['fichier' => new UploadedFile($chemin, 'fournisseurs.xlsx', null, null, true)], ['Accept' => 'application/json']);
    }

    private function trouver(string $nom): ?Fournisseur
    {
        return Fournisseur::withoutGlobalScopes()->where('agency_id', $this->agence->id)->where('nom', $nom)->first();
    }

    private function fournisseur(array $d, ?Agency $a = null): Fournisseur
    {
        return Fournisseur::withoutGlobalScopes()->create($d + ['agency_id' => ($a ?? $this->agence)->id]);
    }

    /** @return array<int, array<int, mixed>> */
    private function lire(string $contenu, int $feuille = 0): array
    {
        $chemin = tempnam(sys_get_temp_dir(), 'exp') . '.xlsx';
        file_put_contents($chemin, $contenu);

        return IOFactory::load($chemin)->getSheet($feuille)->toArray();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function import_adds_completes_and_never_overwrites_nor_duplicates(): void
    {
        $this->fournisseur(['nom' => 'Air Sénégal', 'telephone' => '33 111 11 11']);
        $this->fournisseur(['nom' => 'Sunu', 'type' => 'assurances', 'email' => 'sunu@exemple.sn']);

        $this->importer([
            ['Nom', 'Type', 'Téléphone', 'Email', 'Site web', 'Note'],
            [' air  SÉNÉGAL ', "Billets d'avion", '33 999 99 99', 'Ventes@Exemple.sn', '', ''],
            ['VFS Global', 'Centre de visa', 338000000, '', 'vfsglobal.com', 'Rendez-vous en ligne'],
            ['', '', '', '', '', ''],
            ['Loueur X', 'Chose inconnue', '', '', '', ''],
            ['vfs global', '', '', '', '', ''],
            ['Sans email valide', 'Hôtels', '', 'pas-un-email', '', ''],
            ['', 'Hôtels', '77 000 00 00', '', '', ''],
            ['Autre assureur', 'Assureur', '', 'sunu@exemple.sn', '', ''],
        ], [['Nom'], ['Feuille à ignorer']])->assertOk()
            ->assertJsonPath('ajoutes', 2)->assertJsonPath('completes', 1)->assertJsonPath('inchanges', 1)->assertJsonPath('nb_erreurs', 3)
            ->assertJsonPath('erreurs.0.ligne', 7)->assertJsonPath('erreurs.1.ligne', 8)->assertJsonPath('erreurs.2.ligne', 9)
            ->assertJsonPath('remarques.0.ligne', 5);

        $air = $this->trouver('Air Sénégal');
        $this->assertSame('33 111 11 11', $air->telephone, 'Le téléphone enregistré n’est pas écrasé.');
        $this->assertSame(['billets', 'ventes@exemple.sn'], [$air->type, $air->email], 'Les champs vides sont complétés.');
        $vfs = $this->trouver('VFS Global');
        $this->assertSame(['visas', '338000000', 'vfsglobal.com'], [$vfs->type, $vfs->telephone, $vfs->site_web]);
        $this->assertNull($this->trouver('Loueur X')->type, 'Un type inconnu reste à préciser.');
        $this->assertNull($this->trouver('Feuille à ignorer'));
        $this->assertSame(4, Fournisseur::withoutGlobalScopes()->where('agency_id', $this->agence->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_csv_with_semicolons_is_read_and_a_bad_file_is_refused(): void
    {
        $envoyer = fn (string $nom, string $contenu) => $this->post('/api/fournisseurs/import', ['fichier' => UploadedFile::fake()->createWithContent($nom, $contenu)], ['Accept' => 'application/json']);

        $envoyer('f.csv', "Nom;Type;Téléphone\nTerrou-Bi;Hôtel;33 839 90 39\n")->assertOk()->assertJsonPath('ajoutes', 1);
        $this->assertSame('hotels', $this->trouver('Terrou-Bi')->type);

        $envoyer('f.csv', "Ville;Pays\nDakar;Sénégal\n")->assertStatus(422)->assertJsonValidationErrors('fichier');
        $envoyer('f.pdf', '%PDF-1.4')->assertStatus(422)->assertJsonValidationErrors('fichier');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function export_follows_the_filters_and_can_be_imported_back(): void
    {
        $this->fournisseur(['nom' => 'AXA', 'type' => 'assurances', 'telephone' => '+221 33 000 00 00', 'description' => '=1+1']);
        $this->fournisseur(['nom' => 'Air France', 'type' => 'billets']);
        $this->fournisseur(['nom' => 'SECRET-AUTRE-AGENCE', 'type' => 'assurances'], $this->agence());

        $tout = $this->get('/api/fournisseurs/export')->assertOk();
        $lignes = $this->lire($tout->streamedContent());
        $this->assertSame(['Nom', 'Type', 'Téléphone', 'Email', 'Site web', 'Note', 'Achats', 'À régler'], $lignes[0]);
        $this->assertSame(['Air France', 'AXA'], array_column(array_slice($lignes, 1), 0));
        $this->assertSame("'=1+1", $lignes[2][5], 'Une note ne devient pas une formule.');

        $filtre = $this->lire($this->get('/api/fournisseurs/export?type=assurances')->assertOk()->streamedContent());
        $this->assertSame(['AXA'], array_column(array_slice($filtre, 1), 0));

        // Le fichier exporté, réimporté dans une autre agence, redonne les mêmes fiches
        $autre = $this->agence();
        $chemin = tempnam(sys_get_temp_dir(), 'exp') . '.xlsx';
        file_put_contents($chemin, $tout->streamedContent());
        Tenant::reset();
        $this->actingAs($this->membre($autre), 'sanctum');
        $this->post('/api/fournisseurs/import', ['fichier' => new UploadedFile($chemin, 'f.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('ajoutes', 2)->assertJsonPath('nb_erreurs', 0);
        $axa = Fournisseur::withoutGlobalScopes()->where('agency_id', $autre->id)->where('nom', 'AXA')->first();
        $this->assertSame(['assurances', '+221 33 000 00 00', '=1+1'], [$axa->type, $axa->telephone, $axa->description]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function suppliers_are_found_by_city(): void
    {
        $this->fournisseur(['nom' => 'Les Lauriers Fictifs', 'type' => 'hotels', 'telephone' => '33 800 00 00', 'description' => "Saly.\nContact : Exemple"]);
        $this->fournisseur(['nom' => 'Résidence Test Saly', 'type' => 'hotels', 'description' => 'Saly']);
        $this->fournisseur(['nom' => 'Hôtel Fictif', 'type' => 'hotels', 'description' => 'Kédougou. 100 % prépayé']);
        $noms = fn (string $s) => array_column($this->getJson('/api/fournisseurs?search=' . urlencode($s))->assertOk()->json('data'), 'nom');

        $this->assertSame(['Les Lauriers Fictifs', 'Résidence Test Saly'], $noms('saly'), 'La ville est lue dans la note, sans la casse.');
        $this->assertSame(['Hôtel Fictif'], $noms('kedougou'), 'Les accents ne comptent pas.');
        $this->assertSame(['Les Lauriers Fictifs'], $noms('saly exemple'), 'Tous les mots doivent y être.');
        $this->assertSame(['Les Lauriers Fictifs'], $noms('33 800 00 00'));
        $this->assertSame(['Hôtel Fictif'], $noms('%'), 'Un pour cent tapé est un vrai caractère.');
        $this->assertCount(3, $noms('  '));

        // L'export suit la même recherche
        $lignes = $this->lire($this->get('/api/fournisseurs/export?search=saly')->assertOk()->streamedContent());
        $this->assertSame(['Les Lauriers Fictifs', 'Résidence Test Saly'], array_column(array_slice($lignes, 1), 0));

        // Le formulaire d'un hôtel reçoit la note pour chercher par ville
        $this->assertSame('Saly. Contact : Exemple', collect($this->getJson('/api/reservations/fournisseurs?vente=hotel')->assertOk()->json('data'))->firstWhere('nom', 'Les Lauriers Fictifs')['note']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_template_has_the_import_columns_and_types_are_recognised(): void
    {
        $modele = $this->get('/api/fournisseurs/import/modele')->assertOk()->streamedContent();
        $this->assertSame(['Nom', 'Type', 'Téléphone', 'Email', 'Site web', 'Note'], $this->lire($modele)[0]);
        $this->assertStringContainsString('Une ligne par fournisseur', $this->lire($modele, 1)[0][0]);

        foreach (['Compagnie aérienne' => 'billets', 'Assureur' => 'assurances', 'HOTEL' => 'hotels', 'Location de voitures' => 'voitures',
            'visa' => 'visas', 'Impôts et taxes' => 'impots', 'Divers' => 'autre', '' => null, 'xyz' => null] as $ecrit => $attendu) {
            $this->assertSame($attendu, FournisseursImport::type((string) $ecrit), "Type « {$ecrit} »");
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_visa_request_keeps_its_supplier(): void
    {
        Tenant::set($this->agence->id, false);
        $client = Client::create(['agency_id' => $this->agence->id, 'nom' => 'Diallo', 'prenom' => 'Awa']);
        Tenant::reset();
        $corps = ['client_id' => $client->id, 'pays_destination' => 'France', 'frais_consulaires' => 50000, 'frais_service' => 15000, 'demandeurs' => [['nom' => 'Diallo', 'prenom' => 'Awa']]];

        // Nouveau nom : ajouté aux fournisseurs de visas
        $v = $this->postJson('/api/demandes-visa', $corps + ['fournisseur_nom' => ' VFS  Global '])->assertCreated()->assertJsonPath('fournisseur_nom', 'VFS Global')->json();
        $vfs = $this->trouver('VFS Global');
        $this->assertSame(['visas', $vfs->id], [$vfs->type, $v['fournisseur_id']]);

        // Proposé dans le formulaire de visa, pas un assureur
        $this->fournisseur(['nom' => 'AXA', 'type' => 'assurances']);
        $this->assertSame(['VFS Global'], array_column($this->getJson('/api/reservations/fournisseurs?vente=evisa')->assertOk()->json('data'), 'nom'));

        // Le renommer suit dans la demande ; modifier autre chose ne l'efface pas
        $this->patchJson("/api/reservations/fournisseurs/{$vfs->id}", ['nom' => 'VFS Dakar', 'type' => 'visas'])->assertOk();
        $this->putJson("/api/demandes-visa/{$v['id']}", ['notes' => 'Rendez-vous pris'])->assertOk()->assertJsonPath('fournisseur_nom', 'VFS Dakar');

        // Celui d'une autre agence est refusé ; le retirer est possible
        $etranger = $this->fournisseur(['nom' => 'Ailleurs', 'type' => 'visas'], $this->agence());
        $this->putJson("/api/demandes-visa/{$v['id']}", ['fournisseur_id' => $etranger->id])->assertStatus(422)->assertJsonValidationErrors('fournisseur_id');
        $this->putJson("/api/demandes-visa/{$v['id']}", ['fournisseur_id' => null, 'fournisseur_nom' => null])->assertOk()->assertJsonPath('fournisseur_id', null);
        $this->assertNull(DemandeVisa::withoutGlobalScopes()->find($v['id'])->fournisseur_nom);
    }
}
