<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Produit;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Réservations HÔTEL et VOITURE : détails de prestation, bénéficiaires,
 * création du service au catalogue à partir d'un nom saisi librement.
 *
 * Convention projet : DB live, écritures annulées par DatabaseTransactions.
 */
class HotelCarReservationTest extends TestCase
{
    private User $owner;
    private int $agencyId;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();

        $agency = Agency::create([
            'name'            => 'HotCar ' . Str::random(4),
            'slug'            => 'hot-car-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $this->uniqueRefPrefix(),
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);
        $this->agencyId = $agency->id;

        $this->owner = User::create([
            'agency_id' => $agency->id,
            'nom'       => 'Owner',
            'prenom'    => 'Hot',
            'email'     => 'owner-' . Str::lower(Str::random(10)) . '@test.local',
            'password'  => Hash::make('password'),
            'role'      => User::ROLE_OWNER,
            'actif'     => true,
        ]);

        Tenant::set($this->agencyId, false);
        $this->client = Client::create(['nom' => 'Sonatel', 'telephone' => '+221770000000']);
        Tenant::reset();

        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    private function uniqueRefPrefix(): string
    {
        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        return $prefix;
    }

    private function hotelPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'type'             => 'hotel',
            'client_id'        => $this->client->id,
            'nombre_personnes' => 4,
            'montant_total'    => 360000,
            'hotel_details'    => [
                'etablissement' => 'Hôtel Terrou-Bi',
                'ville'         => 'Dakar',
                'date_arrivee'  => '2027-01-10',
                'date_depart'   => '2027-01-13',
                'nb_chambres'   => 2,
                'type_chambre'  => 'Double',
            ],
        ], $overrides);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function hotel_is_created_from_a_free_name_with_details_and_optional_names(): void
    {
        $res = $this->postJson('/api/reservations', $this->hotelPayload([
            'participants' => [
                ['nom' => 'Diop', 'prenom' => 'Fatou'],
                ['nom' => 'Sow'],
            ],
        ]));

        $res->assertCreated()
            ->assertJsonPath('type', 'hotel')
            ->assertJsonPath('nombre_personnes', 4)
            ->assertJsonPath('hotel_details.etablissement', 'Hôtel Terrou-Bi')
            ->assertJsonPath('hotel_details.date_arrivee', '2027-01-10')
            ->assertJsonPath('hotel_details.date_depart', '2027-01-13')
            ->assertJsonPath('hotel_details.nb_nuits', 3)
            ->assertJsonPath('hotel_details.nb_chambres', 2)
            ->assertJsonPath('produit.nom', 'Hôtel Terrou-Bi')
            ->assertJsonCount(2, 'participants')
            ->assertJsonPath('participants.0.role', 'occupant');

        // Le service a été créé au catalogue de l'agence, une seule fois.
        Tenant::set($this->agencyId, false);
        $this->assertSame(1, Produit::where('type', 'hotel')->where('nom', 'Hôtel Terrou-Bi')->count());
        Tenant::reset();

        // Une 2e réservation du même hôtel réutilise le service.
        $this->postJson('/api/reservations', $this->hotelPayload())->assertCreated();
        Tenant::set($this->agencyId, false);
        $this->assertSame(1, Produit::where('type', 'hotel')->where('nom', 'Hôtel Terrou-Bi')->count());
        Tenant::reset();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function hotel_requires_dates_and_a_name(): void
    {
        $this->postJson('/api/reservations', [
            'type' => 'hotel', 'client_id' => $this->client->id,
            'nombre_personnes' => 1, 'montant_total' => 1000,
        ])->assertStatus(422)->assertJsonValidationErrors(['hotel_details']);

        $this->postJson('/api/reservations', $this->hotelPayload([
            'hotel_details' => ['etablissement' => ''],
        ]))->assertStatus(422)->assertJsonValidationErrors(['produit_id']);

        $this->postJson('/api/reservations', $this->hotelPayload([
            'hotel_details' => ['date_depart' => '2027-01-10'],
        ]))->assertStatus(422)->assertJsonValidationErrors(['hotel_details.date_depart']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function names_cannot_exceed_the_announced_number_of_beneficiaries(): void
    {
        $this->postJson('/api/reservations', $this->hotelPayload([
            'nombre_personnes' => 1,
            'participants'     => [['nom' => 'A'], ['nom' => 'B']],
        ]))->assertStatus(422)->assertJsonValidationErrors(['participants']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function car_accepts_several_beneficiaries_and_stores_rental_details(): void
    {
        $res = $this->postJson('/api/reservations', [
            'type'             => 'voiture',
            'client_id'        => $this->client->id,
            'nombre_personnes' => 3,
            'montant_total'    => 150000,
            'car_details'      => [
                'vehicule'         => 'Toyota Corolla',
                'date_prise'       => '2027-02-01',
                'date_restitution' => '2027-02-04',
                'lieu_prise'       => 'Aéroport AIBD',
                'nb_vehicules'     => 2,
                'avec_chauffeur'   => true,
            ],
        ]);

        $res->assertCreated()
            ->assertJsonPath('type', 'voiture')
            ->assertJsonPath('nombre_personnes', 3) // n'est plus forcé à 1
            ->assertJsonPath('car_details.vehicule', 'Toyota Corolla')
            ->assertJsonPath('car_details.nb_jours', 3)
            ->assertJsonPath('car_details.nb_vehicules', 2)
            ->assertJsonPath('car_details.avec_chauffeur', true)
            ->assertJsonPath('produit.type', 'voiture');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function details_and_names_can_be_updated_and_are_listed(): void
    {
        $id = $this->postJson('/api/reservations', $this->hotelPayload())->assertCreated()->json('id');

        $this->putJson("/api/reservations/{$id}", [
            'nombre_personnes' => 2,
            'hotel_details'    => [
                'etablissement'       => 'Hôtel Terrou-Bi',
                'date_arrivee'        => '2027-01-10',
                'date_depart'         => '2027-01-12',
                'nb_chambres'         => 1,
                'numero_confirmation' => 'CONF-42',
            ],
            'participants' => [['nom' => 'Ba', 'prenom' => 'Khadija']],
        ])->assertSuccessful();

        $this->getJson("/api/reservations/{$id}")
            ->assertOk()
            ->assertJsonPath('hotel_details.nb_nuits', 2)
            ->assertJsonPath('hotel_details.numero_confirmation', 'CONF-42')
            ->assertJsonCount(1, 'participants')
            ->assertJsonPath('participants.0.nom', 'Ba');

        $this->getJson('/api/reservations?per_page=5')->assertOk();
    }
}
