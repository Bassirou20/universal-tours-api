<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Mentions légales et coordonnées de paiement propres à chaque agence
 * (affichées sur ses factures et devis PDF).
 */
class AgencyInvoiceDetailsTest extends TestCase
{
    private User $owner;
    private Agency $agency;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::reset();

        do {
            $prefix = strtoupper(Str::random(3));
        } while (Agency::withTrashed()->where('ref_prefix', $prefix)->exists());

        $this->agency = Agency::create([
            'name'            => 'Facturation ' . Str::random(4),
            'slug'            => 'facturation-' . Str::lower(Str::random(8)),
            'ref_prefix'      => $prefix,
            'plan'            => Agency::PLAN_STANDARD,
            'status'          => Agency::STATUS_ACTIVE,
            'next_billing_at' => now()->addMonth(),
        ]);

        $this->owner = User::create([
            'agency_id' => $this->agency->id,
            'nom'       => 'Owner',
            'prenom'    => 'Fact',
            'email'     => 'owner-' . Str::lower(Str::random(10)) . '@test.local',
            'password'  => Hash::make('password'),
            'role'      => User::ROLE_OWNER,
            'actif'     => true,
        ]);

        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Tenant::reset();
        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function owner_can_save_legal_mentions_and_payment_details(): void
    {
        $this->patchJson('/api/agency/me', [
            'legal_mentions'    => 'NINEA : 012345678 | RC : SN.DKR.2024 B.1',
            'paiement_mobile'   => '+221 77 000 00 00',
            'paiement_virement' => 'SN012 01001 012345678901 23 (Banque Test)',
            'paiement_especes'  => '',
            'paiement_whatsapp' => null,
        ])->assertOk();

        $this->getJson('/api/agency/me')
            ->assertOk()
            ->assertJsonPath('legal_mentions', 'NINEA : 012345678 | RC : SN.DKR.2024 B.1')
            ->assertJsonPath('paiement_mobile', '+221 77 000 00 00')
            ->assertJsonPath('paiement_virement', 'SN012 01001 012345678901 23 (Banque Test)')
            ->assertJsonPath('paiement_whatsapp', null);

        // Seuls les moyens renseignés sont affichés sur les PDF
        $methods = $this->agency->fresh()->paymentMethods();
        $this->assertSame(['Wave / Orange Money', 'Virement'], array_keys($methods));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function agency_without_logo_has_no_logo_on_pdf(): void
    {
        // Plus de logo Universal Tours par défaut : sans logo, le PDF affiche le nom de l'agence
        $this->assertNull($this->agency->fresh()->logoFilePath());
    }
}
