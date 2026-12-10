<?php

namespace App\Services\Payments;

use App\Models\Agency;
use App\Models\SubscriptionPayment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Intégration PayDunya — checkout-invoice (Wave, Orange Money, carte, zone CFA).
 *
 * Flux :
 *  1. createCheckout() crée une facture PayDunya et renvoie l'URL de paiement.
 *  2. L'utilisateur paie sur PayDunya, qui appelle notre webhook (IPN).
 *  3. verifyWebhook() valide le hash (sha512 de la master key).
 *  4. parseWebhook() extrait { reference, status, provider_ref }.
 *
 * Docs : https://paydunya.com/developers
 */
class PaydunyaService implements PaymentProvider
{
    private function config(): array
    {
        return config('services.paydunya');
    }

    private function baseUrl(): string
    {
        $mode = $this->config()['mode'] ?? 'test';
        return $mode === 'live'
            ? 'https://app.paydunya.com/api/v1'
            : 'https://app.paydunya.com/sandbox-api/v1';
    }

    private function headers(): array
    {
        $c = $this->config();
        return [
            'PAYDUNYA-MASTER-KEY'  => $c['master_key'] ?? '',
            'PAYDUNYA-PRIVATE-KEY' => $c['private_key'] ?? '',
            'PAYDUNYA-TOKEN'       => $c['token'] ?? '',
            'PAYDUNYA-PUBLIC-KEY'  => $c['public_key'] ?? '',
            'Content-Type'         => 'application/json',
        ];
    }

    /**
     * Crée une facture PayDunya et renvoie l'URL de redirection.
     *
     * @return array{url:string, token:string}
     * @throws \RuntimeException si la création échoue.
     */
    public function createCheckout(SubscriptionPayment $payment, Agency $agency): array
    {
        $c = $this->config();

        $payload = [
            'invoice' => [
                'total_amount' => $payment->amount,
                'description'  => "Abonnement Hironda — formule {$payment->plan} ({$payment->cycle_months} mois)",
            ],
            'store' => [
                'name' => $c['store_name'] ?? 'Hironda',
            ],
            'actions' => [
                'cancel_url'   => $c['cancel_url'],
                'return_url'   => $c['return_url'],
                'callback_url' => $c['callback_url'],
            ],
            // custom_data nous est renvoyé tel quel dans le webhook → on y met notre référence
            'custom_data' => [
                'reference'  => $payment->reference,
                'agency_id'  => $agency->id,
                'plan'       => $payment->plan,
            ],
        ];

        $res = Http::withHeaders($this->headers())
            ->acceptJson()
            ->post($this->baseUrl() . '/checkout-invoice/create', $payload);

        $body = $res->json();

        if (! $res->successful() || ($body['response_code'] ?? null) !== '00') {
            Log::error('PayDunya checkout failed', ['status' => $res->status(), 'body' => $body]);
            throw new \RuntimeException($body['response_text'] ?? 'Échec de la création du paiement PayDunya.');
        }

        $token = $body['token'] ?? null;
        $url   = $body['checkout_url']
            ?? ($token ? "https://paydunya.com/checkout/invoice/{$token}" : null);

        if (! $url || ! $token) {
            throw new \RuntimeException('Réponse PayDunya invalide (URL/token manquant).');
        }

        return ['url' => $url, 'token' => $token];
    }

    /**
     * Vérifie l'authenticité du webhook PayDunya : le champ `hash` doit être
     * le sha512 de la master key.
     */
    public function verifyWebhook(array $payload): bool
    {
        $master = $this->config()['master_key'] ?? '';
        $hash   = $payload['hash'] ?? ($payload['data']['hash'] ?? null);

        if (! $master || ! $hash) {
            return false;
        }

        return hash_equals(hash('sha512', $master), (string) $hash);
    }

    /**
     * Normalise le payload webhook.
     *
     * @return array{reference:?string, paid:bool, provider_ref:?string, status:?string, amount:?int}
     */
    public function parseWebhook(array $payload): array
    {
        $data = $payload['data'] ?? $payload;

        $status = strtolower((string) ($data['status'] ?? ''));
        $reference = $data['custom_data']['reference']
            ?? ($payload['custom_data']['reference'] ?? null);
        $token = $data['invoice']['token'] ?? ($data['token'] ?? null);

        // Montant réellement facturé (PayDunya renvoie total_amount dans l'invoice).
        $amount = $data['invoice']['total_amount']
            ?? ($data['total_amount'] ?? null);

        return [
            'reference'    => $reference,
            'paid'         => $status === 'completed',
            'provider_ref' => $token,
            'status'       => $status,
            'amount'       => $amount !== null ? (int) round((float) $amount) : null,
        ];
    }

    /**
     * Réconfirme une facture directement auprès de PayDunya (source de vérité).
     *
     * GET /checkout-invoice/confirm/{token} → renvoie le statut réel de la
     * facture côté PayDunya. On l'utilise pour ne pas dépendre uniquement du
     * payload IPN (défense supplémentaire contre un IPN falsifié/rejoué).
     *
     * @return array{reference:?string, paid:bool, provider_ref:?string, status:?string, amount:?int}|null
     */
    public function reconfirm(?string $providerToken): ?array
    {
        if (! $providerToken) {
            return null;
        }

        try {
            $res = Http::withHeaders($this->headers())
                ->acceptJson()
                ->timeout(15)
                ->get($this->baseUrl() . '/checkout-invoice/confirm/' . $providerToken);
        } catch (\Throwable $e) {
            Log::warning('PayDunya reconfirm: requête échouée', [
                'token' => $providerToken,
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        $body = $res->json();

        if (! $res->successful() || ($body['response_code'] ?? null) !== '00') {
            Log::warning('PayDunya reconfirm: réponse non conforme', [
                'token'  => $providerToken,
                'status' => $res->status(),
                'body'   => $body,
            ]);
            return null;
        }

        $status  = strtolower((string) ($body['status'] ?? ''));
        $invoice = $body['invoice'] ?? [];
        $amount  = $invoice['total_amount'] ?? ($body['total_amount'] ?? null);
        $reference = $invoice['custom_data']['reference']
            ?? ($body['custom_data']['reference'] ?? null);

        return [
            'reference'    => $reference,
            'paid'         => $status === 'completed',
            'provider_ref' => $providerToken,
            'status'       => $status,
            'amount'       => $amount !== null ? (int) round((float) $amount) : null,
        ];
    }
}
