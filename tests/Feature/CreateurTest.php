<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Agency;
use App\Models\Client;
use App\Models\Depense;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Qui a créé chaque fiche : rempli tout seul, renvoyé dans les listes et les
 * fiches (nom et photo seulement), filtrable par membre, impossible à changer
 * par un formulaire, et limité à l'agence.
 */
class CreateurTest extends TestCase
{
    private Agency $agence;
    private User $owner;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        [$this->agence, $this->owner, $this->agent] = $this->agence();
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
            'name' => 'Createur ' . Str::random(4), 'slug' => 'createur-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $mk = fn (string $role, string $prenom) => User::create([
            'agency_id' => $a->id, 'nom' => 'Ndiaye', 'prenom' => $prenom, 'role' => $role, 'actif' => true,
            'email' => $role . '-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);

        return [$a, $mk(User::ROLE_OWNER, 'Awa'), $mk(User::ROLE_AGENT, 'Moussa')];
    }

    private function creerClient(User $u, string $nom, array $plus = []): array
    {
        $this->actingAs($u, 'sanctum');

        return $this->postJson('/api/clients', ['nom' => $nom, 'prenom' => 'Fatou'] + $plus)->assertCreated()->json();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function la_personne_connectee_est_notee_et_ne_peut_pas_etre_changee(): void
    {
        $c = $this->creerClient($this->agent, 'Sarr', ['created_by' => $this->owner->id]);
        $id = $c['id'] ?? $c['data']['id'];

        $this->assertSame($this->agent->id, Client::withoutGlobalScopes()->find($id)->created_by, 'Un formulaire ne choisit pas le créateur.');

        $this->actingAs($this->owner, 'sanctum');
        $fiche = $this->getJson("/api/clients/{$id}")->assertOk()->json();
        $createur = $fiche['createur'] ?? $fiche['data']['createur'];
        $this->assertSame(['id' => $this->agent->id, 'prenom' => 'Moussa', 'nom' => 'Ndiaye', 'photo_url' => null], $createur);

        // Une modification ne change pas le créateur
        $this->putJson("/api/clients/{$id}", ['nom' => 'Sarr', 'prenom' => 'Fatou', 'created_by' => $this->owner->id])->assertOk();
        $this->assertSame($this->agent->id, Client::withoutGlobalScopes()->find($id)->created_by);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function le_proprietaire_filtre_une_liste_par_membre(): void
    {
        $this->creerClient($this->agent, 'Sarr');
        $this->creerClient($this->agent, 'Fall');
        $this->creerClient($this->owner, 'Ba');

        $this->actingAs($this->owner, 'sanctum');
        $tous = $this->getJson('/api/clients?per_page=50')->assertOk()->json('data');
        $this->assertCount(3, $tous);
        $this->assertArrayNotHasKey('email', $tous[0]['createur'], 'Juste le nom et la photo.');

        $duMembre = $this->getJson('/api/clients?per_page=50&cree_par=' . $this->agent->id)->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['Sarr', 'Fall'], array_column($duMembre, 'nom'));
        $this->assertSame([$this->agent->id], array_values(array_unique(array_column(array_column($duMembre, 'createur'), 'id'))));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function depenses_cotations_et_visas_gardent_leur_createur(): void
    {
        $c = $this->creerClient($this->owner, 'Sarr');
        $clientId = $c['id'] ?? $c['data']['id'];

        $this->actingAs($this->agent, 'sanctum');
        $this->postJson('/api/depenses', ['date_depense' => now()->toDateString(), 'categorie' => 'transport', 'libelle' => 'Taxi', 'montant' => 5000])->assertCreated();
        $cotation = $this->postJson('/api/cotations', [
            'titre' => 'Séjour', 'client_id' => $clientId, 'pax_payants' => 2, 'gratuites' => 0,
            'marge_pct' => 10, 'commission_pct' => 0, 'frais_dossier' => 0, 'imprevus' => 0, 'arrondi' => 0,
            'lignes' => [['categorie' => 'Hébergement', 'prestation' => 'Hôtel', 'cout_unitaire' => 50000, 'type' => 'variable']],
        ])->assertCreated()->json('id');
        $visa = $this->postJson('/api/demandes-visa', [
            'client_id' => $clientId, 'pays_destination' => 'France', 'frais_consulaires' => 60000, 'frais_service' => 20000,
            'demandeurs' => [['prenom' => 'Fatou', 'nom' => 'Sarr']],
        ])->assertStatus(201)->json('id');

        $this->actingAs($this->owner, 'sanctum');
        $depenses = $this->getJson('/api/depenses?cree_par=' . $this->agent->id)->assertOk()->json('data');
        $this->assertSame('Moussa', $depenses[0]['createur']['prenom']);
        $this->assertSame([], $this->getJson('/api/depenses?cree_par=' . $this->owner->id)->assertOk()->json('data'));

        $this->assertSame($this->agent->id, $this->getJson("/api/cotations/{$cotation}")->assertOk()->json('createur.id'));
        $this->assertSame($this->agent->id, $this->getJson("/api/demandes-visa/{$visa}")->assertOk()->json('createur.id'));

        // Les cotations et les visas entrent aussi au journal d'activité
        Tenant::set($this->agence->id, false);
        $journal = ActivityLog::where('action', 'created')->whereIn('model_type', ['Cotation', 'DemandeVisa'])->pluck('user_id', 'model_type');
        $this->assertSame($this->agent->id, $journal['Cotation'] ?? null);
        $this->assertSame($this->agent->id, $journal['DemandeVisa'] ?? null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function un_paiement_garde_qui_l_a_enregistre(): void
    {
        $this->actingAs($this->agent, 'sanctum');
        Tenant::set($this->agence->id, false);
        $f = Facture::create(['agency_id' => $this->agence->id, 'numero' => 'F-' . Str::random(6), 'date_facture' => now()->toDateString(),
            'montant_sous_total' => 100000, 'montant_taxes' => 0, 'montant_total' => 100000, 'statut' => 'emis']);
        $p = $f->paiements()->create(['agency_id' => $this->agence->id, 'montant' => 40000,
            'mode_paiement' => 'especes', 'date_paiement' => now()->toDateString(), 'statut' => 'recu']);
        Tenant::reset();

        $this->assertSame($this->agent->id, $p->user_id);
        $this->assertSame($this->agent->id, $f->fresh()->created_by);

        $this->actingAs($this->owner, 'sanctum');
        $ligne = $this->getJson('/api/paiements?cree_par=' . $this->agent->id)->assertOk()->json('data.0');
        $this->assertSame('Moussa', $ligne['createur']['prenom']);
        $this->assertSame(0, count($this->getJson('/api/factures?cree_par=' . $this->owner->id)->assertOk()->json('data')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function sans_personne_connectee_le_createur_reste_vide(): void
    {
        Tenant::set($this->agence->id, false);
        $d = Depense::create(['agency_id' => $this->agence->id, 'date_depense' => now()->toDateString(), 'categorie' => 'transport', 'libelle' => 'Import', 'montant' => 1000]);
        $this->assertNull($d->created_by, "On n'invente pas d'auteur.");
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function l_equipe_est_listee_pour_tous_mais_seulement_son_agence(): void
    {
        [, $autreOwner, $autreAgent] = $this->agence();

        $this->actingAs($this->agent, 'sanctum');
        $equipe = $this->getJson('/api/equipe')->assertOk()->json();

        $this->assertEqualsCanonicalizing([$this->owner->id, $this->agent->id], array_column($equipe, 'id'), "Pas les membres d'une autre agence.");
        $this->assertSame(['id', 'prenom', 'nom', 'photo_url', 'actif'], array_keys($equipe[0]), 'Ni email ni rôle.');
        $this->assertNotContains($autreAgent->id, array_column($equipe, 'id'));
        $this->assertNotContains($autreOwner->id, array_column($equipe, 'id'));
    }
}
