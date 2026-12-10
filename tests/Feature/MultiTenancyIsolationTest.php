<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Models\User;
use App\Support\Tenant;
use Tests\TestCase;

/**
 * Test d'isolation multi-tenancy.
 *
 * Vérifie que :
 *   1. Le Global Scope filtre bien les requêtes Eloquent par agence
 *   2. L'auto-injection de agency_id fonctionne à la création
 *   3. Le super_admin (Tenant::reset) voit toutes les agences
 *   4. Un user d'une agence ne peut PAS voir/référencer les données d'une autre
 *
 * Lance avec : php artisan test --filter=MultiTenancyIsolationTest
 */
class MultiTenancyIsolationTest extends TestCase
{
    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_isolates_clients_between_agencies(): void
    {
        // withoutGlobalScopes() retire AUSSI le scope SoftDeletes : on exclut donc
        // explicitement les corbeilles pour comparer à la même base que le count() scopé.
        $unicliCount = Client::withoutGlobalScopes()->whereNull('deleted_at')->where('agency_id', 1)->count();
        $saharaCount = Client::withoutGlobalScopes()->whereNull('deleted_at')->where('agency_id', 2)->count();

        // En tant qu'Universal Tours
        Tenant::set(1, false);
        $this->assertEquals($unicliCount, Client::count(), 'Universal Tours doit voir ses propres clients');

        // En tant que Sahara Voyages
        Tenant::set(2, false);
        $this->assertEquals($saharaCount, Client::count(), 'Sahara Voyages doit voir ses propres clients');

        // En tant que super_admin (sans tenant) : il voit l'ensemble des clients
        // non supprimés, toutes agences confondues (≥ ceux des agences 1 et 2).
        Tenant::reset();
        $allClients = Client::withoutGlobalScopes()->whereNull('deleted_at')->count();
        $this->assertEquals(
            $allClients,
            Client::count(),
            'Le super_admin doit voir tous les clients'
        );
        $this->assertGreaterThanOrEqual(
            $unicliCount + $saharaCount,
            Client::count(),
            'Le total doit inclure au moins les clients des agences 1 et 2'
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_isolates_reservations_between_agencies(): void
    {
        $unicliCount = Reservation::withoutGlobalScopes()->whereNull('deleted_at')->where('agency_id', 1)->count();
        $saharaCount = Reservation::withoutGlobalScopes()->whereNull('deleted_at')->where('agency_id', 2)->count();

        Tenant::set(1, false);
        $this->assertEquals($unicliCount, Reservation::count());

        Tenant::set(2, false);
        $this->assertEquals($saharaCount, Reservation::count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_isolates_factures_between_agencies(): void
    {
        Tenant::set(2, false);
        $count = Facture::count();

        // Aucune facture de UT (id=1) ne doit apparaître dans la liste Sahara
        $factureIds = Facture::pluck('id');
        $crossAgencyFactures = Facture::withoutGlobalScopes()
            ->whereIn('id', $factureIds)
            ->where('agency_id', '!=', 2)
            ->count();

        $this->assertEquals(0, $crossAgencyFactures, 'Aucune facture cross-agence ne doit fuir');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_isolates_paiements_between_agencies(): void
    {
        // Les paiements sont scopés directement (pas par cascade)
        Tenant::set(1, false);
        $uniPaiements = Paiement::count();

        Tenant::set(2, false);
        $saharaPaiements = Paiement::count();

        $this->assertNotEquals(
            $uniPaiements,
            $saharaPaiements,
            'Les paiements doivent être différents entre agences (sauf cas particulier vide)'
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_auto_injects_agency_id_on_create(): void
    {
        Tenant::set(2, false);

        $client = Client::create([
            'nom'    => 'Test',
            'prenom' => 'AutoInject',
            'email'  => 'autoinject-' . uniqid() . '@test.com',
        ]);

        $this->assertEquals(2, $client->agency_id, 'agency_id doit être auto-injecté à la création');

        // Cleanup
        $client->delete();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function exists_in_tenant_helper_blocks_cross_agency_references(): void
    {
        $unicliId = Client::withoutGlobalScopes()->where('agency_id', 1)->first()?->id;
        $this->assertNotNull($unicliId, 'Pré-requis : il faut au moins un client UT');

        // En tant que Sahara, on tente de référencer un client UT
        Tenant::set(2, false);

        $validator = \Validator::make(
            ['client_id' => $unicliId],
            ['client_id' => ['required', existsInTenant('clients')]]
        );

        $this->assertTrue(
            $validator->fails(),
            'La validation doit refuser une référence cross-agence'
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function users_are_scoped_by_agency(): void
    {
        $uniUsers    = User::where('agency_id', 1)->count();
        $saharaUsers = User::where('agency_id', 2)->count();

        $this->assertGreaterThan(0, $uniUsers, 'Universal Tours doit avoir des users');
        $this->assertGreaterThan(0, $saharaUsers, 'Sahara doit avoir des users');
        $this->assertNotEquals($uniUsers, $saharaUsers, 'Les comptes doivent différer');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reference_prefix_is_agency_specific(): void
    {
        $uniAgency    = Agency::find(1);
        $saharaAgency = Agency::find(2);

        $this->assertEquals('UTA', $uniAgency->ref_prefix);
        $this->assertEquals('SHV', $saharaAgency->ref_prefix);
        $this->assertNotEquals($uniAgency->ref_prefix, $saharaAgency->ref_prefix);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function facture_numero_is_isolated_per_agency(): void
    {
        Tenant::set(1, false);
        $uniNumero = Facture::generateNumero();
        $this->assertStringStartsWith('UTA-FAC-', $uniNumero);

        Tenant::set(2, false);
        $saharaNumero = Facture::generateNumero();
        $this->assertStringStartsWith('SHV-FAC-', $saharaNumero);
    }
}
