<?php

namespace Tests\Unit;

use App\Services\Payments\PaydunyaService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tests unitaires du provider PayDunya.
 *
 * Couvre la logique pure (parsing, vérification de signature) et la
 * réconfirmation serveur (avec Http::fake — aucun appel réseau réel).
 *
 * Lance avec : php artisan test --filter=PaydunyaServiceTest
 */
class PaydunyaServiceTest extends TestCase
{
    private function service(): PaydunyaService
    {
        // master_key fixe pour des hashs déterministes + mode test (sandbox).
        config([
            'services.paydunya.master_key' => 'test_master_key',
            'services.paydunya.mode'       => 'test',
        ]);

        return app(PaydunyaService::class);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parse_webhook_extracts_reference_amount_and_status(): void
    {
        $parsed = $this->service()->parseWebhook([
            'data' => [
                'status'      => 'completed',
                'invoice'     => ['token' => 'tok_123', 'total_amount' => 30000],
                'custom_data' => ['reference' => 'sub_ref_abc'],
            ],
        ]);

        $this->assertSame('sub_ref_abc', $parsed['reference']);
        $this->assertTrue($parsed['paid']);
        $this->assertSame('tok_123', $parsed['provider_ref']);
        $this->assertSame('completed', $parsed['status']);
        $this->assertSame(30000, $parsed['amount']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function parse_webhook_marks_non_completed_as_unpaid(): void
    {
        $parsed = $this->service()->parseWebhook([
            'data' => [
                'status'      => 'cancelled',
                'invoice'     => ['token' => 'tok_x'],
                'custom_data' => ['reference' => 'sub_ref'],
            ],
        ]);

        $this->assertFalse($parsed['paid']);
        $this->assertSame('cancelled', $parsed['status']);
        $this->assertNull($parsed['amount']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function verify_webhook_accepts_valid_hash(): void
    {
        $svc  = $this->service();
        $hash = hash('sha512', 'test_master_key');

        $this->assertTrue($svc->verifyWebhook(['data' => ['hash' => $hash]]));
        $this->assertTrue($svc->verifyWebhook(['hash' => $hash]));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function verify_webhook_rejects_invalid_or_missing_hash(): void
    {
        $svc = $this->service();

        $this->assertFalse($svc->verifyWebhook(['hash' => 'wrong']));
        $this->assertFalse($svc->verifyWebhook([]), 'hash absent doit être rejeté');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reconfirm_returns_authoritative_status_from_provider(): void
    {
        Http::fake([
            'app.paydunya.com/*' => Http::response([
                'response_code' => '00',
                'status'        => 'completed',
                'invoice'       => [
                    'token'        => 'tok_999',
                    'total_amount' => 50000,
                    'custom_data'  => ['reference' => 'sub_reconf'],
                ],
            ], 200),
        ]);

        $parsed = $this->service()->reconfirm('tok_999');

        $this->assertNotNull($parsed);
        $this->assertTrue($parsed['paid']);
        $this->assertSame(50000, $parsed['amount']);
        $this->assertSame('sub_reconf', $parsed['reference']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reconfirm_returns_null_when_provider_response_is_not_ok(): void
    {
        Http::fake([
            'app.paydunya.com/*' => Http::response(['response_code' => '1001'], 200),
        ]);

        $this->assertNull($this->service()->reconfirm('tok_bad'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reconfirm_returns_null_without_token(): void
    {
        $this->assertNull($this->service()->reconfirm(null));
    }
}
