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
    public function agency_without_logo_shows_the_hironda_logo_until_it_adds_its_own(): void
    {
        $agence = $this->agency->fresh();
        $this->assertNull($agence->logo_url);
        $this->assertSame(public_path('email/hironda-logo.png'), $agence->logoFilePath());
        $this->assertFileExists($agence->logoFilePath());

        // Les e-mails à ses clients aussi, avec son nom écrit dessous
        $expediteur = \App\Support\ExpediteurAgence::pour($agence);
        $this->assertStringEndsWith('/email/hironda-logo.png', $expediteur['logo']);
        $entete = view()->file(resource_path('views/vendor/mail/html/entete-agence.blade.php'), ['agence' => $expediteur])->render();
        $this->assertStringContainsString('hironda-logo.png', $entete);
        $this->assertStringContainsString(e($agence->name), $entete);

        // Dès qu'elle met le sien, c'est le sien (fichier introuvable : son nom, pas celui de Hironda)
        $agence->forceFill(['logo_url' => 'http://localhost/storage/agency-logos/absent.png']);
        $this->assertNull($agence->logoFilePath());
        $expediteur = \App\Support\ExpediteurAgence::pour($agence);
        $this->assertSame('http://localhost/storage/agency-logos/absent.png', $expediteur['logo']);
        $this->assertFalse($expediteur['logo_hironda']);
    }
}
