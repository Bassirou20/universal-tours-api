<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Depense;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Le montant hors fees d'une réservation (billet, assurance) est une dépense
 * d'achat, tenue à jour automatiquement avec la réservation.
 */
class ReservationDepenseTest extends TestCase
{
    private User $owner;
    private Client $client;
    private int $agencyId;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();
        do { $prefix = strtoupper(Str::random(3)); } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());
        $agency = Agency::create([
            'name' => 'Achat ' . Str::random(4), 'slug' => 'achat-' . Str::lower(Str::random(8)), 'ref_prefix' => $prefix,
            'plan' => Agency::PLAN_STANDARD, 'status' => Agency::STATUS_ACTIVE, 'next_billing_at' => now()->addMonth(),
        ]);
        $this->agencyId = $agency->id;
        $this->owner = User::create([
            'agency_id' => $agency->id, 'nom' => 'Owner', 'prenom' => 'Test', 'role' => User::ROLE_OWNER, 'actif' => true,
            'email' => 'achat-' . Str::lower(Str::random(10)) . '@test.local', 'password' => Hash::make('password'),
        ]);
        Tenant::set($agency->id, false);
        $this->client = Client::create(['agency_id' => $agency->id, 'nom' => 'Sarr', 'prenom' => 'Fatou']);
        Tenant::reset();
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function billet(array $o = []): array
    {
        return $this->postJson('/api/reservations', array_merge([
            'type' => 'billet_avion', 'client_id' => $this->client->id, 'passenger_is_client' => true,
            'montant_sous_total' => 450000, 'montant_taxes' => 25000, 'montant_total' => 475000,
            'flight_details' => ['ville_depart' => 'Dakar', 'ville_arrivee' => 'Paris', 'date_depart' => now()->addMonth()->toDateString(), 'compagnie' => 'Air Sénégal'],
        ], $o))->assertCreated()->json();
    }

    private function achat(int $reservationId): ?Depense
    {
        return Depense::withoutGlobalScopes()->where('reservation_id', $reservationId)->where('source', 'reservation')->first();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_ticket_creates_its_purchase_expense_at_the_amount_excluding_fees(): void
    {
        $r = $this->billet();
        $d = $this->achat($r['id']);

        $this->assertNotNull($d, 'La dépense d’achat est créée avec la réservation.');
        $this->assertEquals(450000, $d->montant, 'Montant hors fees (les fees restent la marge).');
        $this->assertSame('achat_billet', $d->categorie);
        $this->assertSame('paye', $d->statut);
        $this->assertSame('Air Sénégal', $d->fournisseur_nom);
        $this->assertStringContainsString('Dakar - Paris', $d->libelle);
        $this->assertSame($r['reference'], $d->reference);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_expense_follows_the_reservation_and_keeps_manual_follow_up(): void
    {
        $r = $this->billet();
        $d = $this->achat($r['id']);

        // Le suivi du règlement saisi à la main est conservé ; le montant, lui, ne se modifie pas ici
        $this->putJson("/api/depenses/{$d->id}", ['statut' => 'en_attente', 'notes' => 'À régler au consolidateur', 'montant' => 1])->assertOk();
        $d->refresh();
        $this->assertSame('en_attente', $d->statut);
        $this->assertEquals(450000, $d->montant);

        // Prix d'achat corrigé sur la réservation : la dépense suit
        $this->putJson("/api/reservations/{$r['id']}", ['montant_sous_total' => 470000, 'montant_taxes' => 25000, 'montant_total' => 495000])->assertOk();
        $d->refresh();
        $this->assertEquals(470000, $d->montant);
        $this->assertSame('en_attente', $d->statut, 'Le statut saisi à la main est conservé.');
        $this->assertSame('À régler au consolidateur', $d->notes);

        // Suppression directe refusée
        $this->deleteJson("/api/depenses/{$d->id}")->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function cancelling_the_reservation_removes_the_purchase_expense(): void
    {
        $r = $this->billet();
        $this->assertNotNull($this->achat($r['id']));
        $this->postJson("/api/reservations/{$r['id']}/annuler")->assertSuccessful();
        $this->assertNull($this->achat($r['id']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function no_expense_without_a_separate_purchase_price(): void
    {
        $hotel = $this->postJson('/api/reservations', [
            'type' => 'hotel', 'client_id' => $this->client->id, 'montant_total' => 90000, 'nombre_personnes' => 2,
            'hotel_details' => ['etablissement' => 'Hôtel Test', 'date_arrivee' => now()->addDays(5)->toDateString(), 'date_depart' => now()->addDays(7)->toDateString()],
        ])->assertCreated()->json();
        $this->assertNull($this->achat($hotel['id']), 'Hôtels et voitures : pas de prix d’achat, pas de dépense.');

        $sansAchat = $this->billet(['montant_sous_total' => 0, 'montant_taxes' => 25000, 'montant_total' => 25000]);
        $this->assertNull($this->achat($sansAchat['id']));
    }
}
