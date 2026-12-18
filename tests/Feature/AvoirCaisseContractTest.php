<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\ClientAvoir;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Verrouille le PONT caisse ↔ portefeuille d'avoirs :
 *   - régler une facture avec mode_paiement = « avoir » crée un Paiement ET une
 *     ligne ClientAvoir(utilisation) miroir, et fait baisser le solde du client ;
 *   - solde insuffisant => 422 + rollback (ni paiement, ni utilisation) ;
 *   - les DEUX points d'encaissement (encaisser + factures/{f}/paiements) sont couverts ;
 *   - destroy d'une ligne d'avoir : recalcule les snapshots solde_apres restants
 *     et REFUSE (422) une suppression qui rendrait le solde négatif ;
 *   - destroy reste réservé à l'admin (403 sinon).
 *
 * Infra de test : DB live MySQL (les migrations sont spécifiques MySQL — ENUM,
 * lockForUpdate) MAIS chaque test s'exécute dans une transaction annulée à la
 * fin (DatabaseTransactions). Plus de nettoyage manuel en tearDown, et la charge
 * d'écritures « commitées » sur MySQL chute (ce qui évite la coupure de
 * connexion observée en pleine suite). Les DB::transaction() applicatifs
 * deviennent de simples SAVEPOINT imbriqués — les tests de rollback (422)
 * restent donc valides.
 *
 * Lance avec : php artisan test --filter=AvoirCaisseContractTest
 */
class AvoirCaisseContractTest extends TestCase
{

    private User $owner;
    private User $admin;
    private int $agencyId;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();

        $agency = $this->makeAgency();
        $this->agencyId = $agency->id;
        $this->owner    = $this->makeUser($agency->id, User::ROLE_OWNER);
        $this->admin    = $this->makeUser($agency->id, User::ROLE_ADMIN);

        Tenant::set($this->agencyId, false);
        $this->client = $this->makeClient($this->agencyId);
        Tenant::reset();
    }

    protected function tearDown(): void
    {
        // DatabaseTransactions annule toutes les écritures du test : aucun
        // nettoyage manuel nécessaire. On remet juste le contexte de tenant à
        // zéro pour ne pas fuiter d'un test à l'autre.
        Tenant::reset();
        parent::tearDown();
    }

    // ── Helpers de fabrication ───────────────────────────────────────────────

    private function makeAgency(): Agency
    {
        $agency = Agency::create([
            'name'            => 'Avoir ' . Str::random(4),
            'slug'            => 'avoir-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $this->uniqueRefPrefix(),
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);

        return $agency;
    }

    private function makeUser(int $agencyId, string $role): User
    {
        $user = User::create([
            'agency_id' => $agencyId,
            'nom'       => ucfirst($role),
            'prenom'    => 'Avoir',
            'email'     => $role . '-' . Str::lower(Str::random(10)) . '@test.local',
            'password'  => Hash::make('password'),
            'role'      => $role,
            'actif'     => true,
        ]);

        return $user;
    }

    private function makeClient(int $agencyId): Client
    {
        $client = Client::create([
            'agency_id' => $agencyId,
            'nom'       => 'Sow',
            'prenom'    => 'Mariam',
            'email'     => 'client-' . Str::lower(Str::random(10)) . '@test.local',
        ]);

        return $client;
    }

    private function makeReservation(float $montant): Reservation
    {
        Tenant::set($this->agencyId, false);
        $reservation = Reservation::create([
            'agency_id'     => $this->agencyId,
            'client_id'     => $this->client->id,
            'type'          => Reservation::TYPE_HOTEL,
            'reference'     => 'RES-' . strtoupper(Str::random(8)),
            'statut'        => Reservation::STATUT_EN_ATTENTE,
            'montant_total' => $montant,
        ]);
        Tenant::reset();

        return $reservation;
    }

    private function uniqueRefPrefix(): string
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        return $prefix;
    }

    private function auth(User $user): void
    {
        $this->actingAs($user, 'sanctum');
    }

    /** Crée un mouvement d'avoir via l'API et renvoie l'id de la ligne. */
    private function makeAvoir(string $type, float $montant): int
    {
        return (int) $this->postJson('/api/avoirs', [
            'client_id' => $this->client->id,
            'type'      => $type,
            'montant'   => $montant,
        ])->assertStatus(201)->json('avoir.id');
    }

    private function solde(): float
    {
        return (float) $this->getJson("/api/clients/{$this->client->id}/solde-avoir")
            ->assertStatus(200)
            ->json('solde');
    }

    private function utilisationsSum(): float
    {
        return (float) ClientAvoir::withoutGlobalScopes()
            ->where('client_id', $this->client->id)
            ->where('type', 'utilisation')
            ->whereNull('annule_le')->sum('montant');
    }

    // ── Encaissement par avoir (path: /reservations/{r}/encaisser) ───────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function encaisser_par_avoir_cree_une_utilisation_et_baisse_le_solde(): void
    {
        $this->auth($this->owner);
        $this->makeAvoir('depot', 500);

        $reservation = $this->makeReservation(300);

        $res = $this->postJson("/api/reservations/{$reservation->id}/encaisser", [
            'montant'       => 200,
            'mode_paiement' => Paiement::MODE_AVOIR,
        ])->assertStatus(201);

        // Un paiement de mode « avoir » a bien été enregistré dans la caisse.
        $this->assertSame(Paiement::MODE_AVOIR, $res->json('factures.0.paiements.0.mode_paiement'));

        // Le portefeuille a été débité d'autant (utilisation miroir).
        $this->assertEqualsWithDelta(200.0, $this->utilisationsSum(), 0.01);
        $this->assertEqualsWithDelta(300.0, $this->solde(), 0.01);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function encaisser_par_avoir_insuffisant_rollback_et_422(): void
    {
        $this->auth($this->owner);
        $this->makeAvoir('depot', 100);

        $reservation = $this->makeReservation(300);

        $this->postJson("/api/reservations/{$reservation->id}/encaisser", [
            'montant'       => 200,
            'mode_paiement' => Paiement::MODE_AVOIR,
        ])->assertStatus(422)->assertJsonStructure(['message']);

        // Rollback : aucune utilisation, solde intact, aucune facture/paiement créés.
        $this->assertEqualsWithDelta(0.0, $this->utilisationsSum(), 0.01);
        $this->assertEqualsWithDelta(100.0, $this->solde(), 0.01);
        $this->assertSame(0, $reservation->factures()->count());
    }

    // ── Encaissement par avoir (path: /factures/{f}/paiements) ───────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function paiement_facture_par_avoir_cree_une_utilisation(): void
    {
        $this->auth($this->owner);
        $this->makeAvoir('depot', 500);

        // Bootstrap d'une facture émise via un 1er paiement en espèces.
        $reservation = $this->makeReservation(300);
        $factureId = (int) $this->postJson("/api/reservations/{$reservation->id}/encaisser", [
            'montant'       => 50,
            'mode_paiement' => 'especes',
        ])->assertStatus(201)->json('factures.0.id');

        // 2e règlement, cette fois par avoir.
        $body = $this->postJson("/api/factures/{$factureId}/paiements", [
            'montant'       => 150,
            'mode_paiement' => Paiement::MODE_AVOIR,
        ])->assertStatus(201);

        $body->assertJsonPath('paiement.mode_paiement', Paiement::MODE_AVOIR);
        $this->assertEqualsWithDelta(100.0, (float) $body->json('remaining'), 0.01); // 300 - 50 - 150

        $this->assertEqualsWithDelta(150.0, $this->utilisationsSum(), 0.01);
        $this->assertEqualsWithDelta(350.0, $this->solde(), 0.01);
    }

    // ── Réversibilité du miroir : suppression / modification du paiement ─────

    /** Règle une réservation par avoir et renvoie l'id du paiement créé. */
    private function encaisserAvoir(int $reservationId, float $montant): int
    {
        return (int) $this->postJson("/api/reservations/{$reservationId}/encaisser", [
            'montant'       => $montant,
            'mode_paiement' => Paiement::MODE_AVOIR,
        ])->assertStatus(201)->json('factures.0.paiements.0.id');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function supprimer_un_paiement_avoir_recrediter_le_solde(): void
    {
        $this->auth($this->owner);
        $this->makeAvoir('depot', 500);
        $reservation = $this->makeReservation(300);

        $paiementId = $this->encaisserAvoir($reservation->id, 200);
        $this->assertEqualsWithDelta(300.0, $this->solde(), 0.01);
        $this->assertEqualsWithDelta(200.0, $this->utilisationsSum(), 0.01);

        // Supprimer le paiement doit restaurer le crédit (miroir annulé).
        $this->deleteJson("/api/paiements/{$paiementId}")->assertStatus(200);

        $this->assertEqualsWithDelta(500.0, $this->solde(), 0.01);
        $this->assertEqualsWithDelta(0.0, $this->utilisationsSum(), 0.01);
        $this->assertSame(
            0,
            ClientAvoir::withoutGlobalScopes()->whereNull('annule_le')->where('paiement_id', $paiementId)->count(),
            "Le miroir d'avoir doit avoir disparu avec le paiement."
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function modifier_le_montant_dun_paiement_avoir_ajuste_lutilisation(): void
    {
        $this->auth($this->owner);
        $this->makeAvoir('depot', 500);
        $reservation = $this->makeReservation(300);

        $paiementId = $this->encaisserAvoir($reservation->id, 200);
        $this->assertEqualsWithDelta(300.0, $this->solde(), 0.01);

        // Réduire le montant à 100 doit ajuster le miroir (solde remonte à 400).
        $this->putJson("/api/paiements/{$paiementId}", ['montant' => 100])->assertStatus(200);

        $this->assertEqualsWithDelta(400.0, $this->solde(), 0.01);
        $this->assertEqualsWithDelta(100.0, $this->utilisationsSum(), 0.01);
        $this->assertSame(
            1,
            ClientAvoir::withoutGlobalScopes()->where('paiement_id', $paiementId)->count(),
            "Il ne doit rester qu'une seule ligne miroir pour ce paiement."
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function modifier_un_paiement_avoir_au_dela_du_solde_est_bloque(): void
    {
        $this->auth($this->owner);
        $this->makeAvoir('depot', 100);
        $reservation = $this->makeReservation(300);

        $paiementId = $this->encaisserAvoir($reservation->id, 100); // solde épuisé
        $this->assertEqualsWithDelta(0.0, $this->solde(), 0.01);

        // Monter à 200 dépasse le solde disponible → 422 + rollback.
        $this->putJson("/api/paiements/{$paiementId}", ['montant' => 200])
            ->assertStatus(422)->assertJsonStructure(['message']);

        // Rien n'a bougé : montant, utilisation et solde inchangés.
        $this->assertEqualsWithDelta(100.0, (float) Paiement::withoutGlobalScopes()->find($paiementId)->montant, 0.01);
        $this->assertEqualsWithDelta(100.0, $this->utilisationsSum(), 0.01);
        $this->assertEqualsWithDelta(0.0, $this->solde(), 0.01);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function changer_le_mode_avoir_vers_especes_recrediter_le_solde(): void
    {
        $this->auth($this->owner);
        $this->makeAvoir('depot', 500);
        $reservation = $this->makeReservation(300);

        $paiementId = $this->encaisserAvoir($reservation->id, 200);
        $this->assertEqualsWithDelta(300.0, $this->solde(), 0.01);

        // Le paiement n'est plus « par avoir » → le miroir doit disparaître.
        $this->putJson("/api/paiements/{$paiementId}", ['mode_paiement' => 'especes'])->assertStatus(200);

        $this->assertEqualsWithDelta(500.0, $this->solde(), 0.01);
        $this->assertEqualsWithDelta(0.0, $this->utilisationsSum(), 0.01);
    }

    // ── destroy : recalcul de la chaîne solde_apres ──────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function destroy_recompute_les_snapshots_solde_apres_restants(): void
    {
        $this->auth($this->admin);

        $a = $this->makeAvoir('depot', 500);        // solde 500
        $b = $this->makeAvoir('depot', 200);        // solde 700
        $c = $this->makeAvoir('utilisation', 300);  // solde 400

        // On supprime le 2e dépôt (200). La chaîne reste cohérente : 500 - 300 = 200.
        $this->deleteJson("/api/avoirs/{$b}")->assertStatus(204);

        $this->assertEqualsWithDelta(200.0, $this->solde(), 0.01);

        // Le snapshot de l'utilisation a été recalé à 200 (au lieu de 500).
        $ligneC = ClientAvoir::withoutGlobalScopes()->find($c);
        $this->assertEqualsWithDelta(200.0, (float) $ligneC->solde_apres, 0.01);

        // Le dépôt initial garde son snapshot 500.
        $ligneA = ClientAvoir::withoutGlobalScopes()->find($a);
        $this->assertEqualsWithDelta(500.0, (float) $ligneA->solde_apres, 0.01);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function destroy_bloque_si_le_solde_deviendrait_negatif(): void
    {
        $this->auth($this->admin);

        $a = $this->makeAvoir('depot', 100);        // solde 100
        $this->makeAvoir('utilisation', 80);        // solde 20

        // Supprimer le dépôt rendrait l'utilisation « orpheline » → solde négatif.
        $this->deleteJson("/api/avoirs/{$a}")->assertStatus(422)->assertJsonStructure(['message']);

        // Rien n'a changé : la ligne existe encore et le solde est intact.
        $this->assertNotNull(ClientAvoir::withoutGlobalScopes()->find($a));
        $this->assertEqualsWithDelta(20.0, $this->solde(), 0.01);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function destroy_est_autorise_pour_owner_mais_pas_pour_agent(): void
    {
        // Un dépôt est créé (peu importe l'auteur).
        $this->auth($this->owner);
        $a = $this->makeAvoir('depot', 100);

        // Un agent ne peut PAS supprimer : interdit (Policy → 403).
        $agent = $this->makeUser($this->agencyId, User::ROLE_AGENT);
        $this->auth($agent);
        $this->deleteJson("/api/avoirs/{$a}")->assertStatus(403);
        $this->assertNotNull(ClientAvoir::withoutGlobalScopes()->find($a));

        // L'owner (responsable d'agence) PEUT supprimer : autorisé (204).
        $this->auth($this->owner);
        $this->deleteJson("/api/avoirs/{$a}")->assertStatus(204);
        $this->assertNotNull(ClientAvoir::withoutGlobalScopes()->find($a)->annule_le, 'Annulée, pas effacée.');
        $this->assertNull(ClientAvoir::find($a));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function encaisser_avec_un_mode_paiement_inconnu_renvoie_422(): void
    {
        // Un mode hors ENUM doit être rejeté par la validation (422) AVANT la BD,
        // et non provoquer un 500 « Data truncated ».
        $this->auth($this->owner);
        $reservation = $this->makeReservation(300);

        $this->postJson("/api/reservations/{$reservation->id}/encaisser", [
            'montant'       => 100,
            'mode_paiement' => 'bitcoin',
        ])->assertStatus(422)->assertJsonValidationErrors('mode_paiement');

        // Aucune facture/paiement n'a été créé.
        $this->assertSame(0, $reservation->factures()->count());
    }

    // ── KPI : agrégats serveur (/avoirs/stats) ───────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function stats_agrege_depots_utilisations_et_solde_global(): void
    {
        $this->auth($this->owner);

        $this->makeAvoir('depot', 500);        // dépôts: 500
        $this->makeAvoir('depot', 200);        // dépôts: 700
        $this->makeAvoir('utilisation', 300);  // utilisations: 300 → solde 400

        $this->getJson('/api/avoirs/stats')
            ->assertStatus(200)
            ->assertJson([
                'total_depots'       => 700,
                'total_utilisations' => 300,
                'solde_global'       => 400,
                'nb_clients'         => 1,
            ]);
    }
}
