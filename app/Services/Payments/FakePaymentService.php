<?php

namespace App\Services\Payments;

use App\Models\Agency;
use App\Models\SubscriptionPayment;

/**
 * Fournisseur de paiement FACTICE — pour le développement uniquement.
 *
 * NE JAMAIS utiliser en production. Activé via BILLING_PROVIDER=fake.
 *
 * Le checkout renvoie vers l'écran « Paiement de test » du site
 * (/agency/abonnement/paiement-test/{reference}). Rien n'est activé tant que
 * l'utilisateur n'a pas choisi « Simuler un paiement réussi » ; ce choix passe
 * par une route authentifiée (POST /api/billing/test/{reference}/payer),
 * fermée en production.
 *
 * Il n'existe PAS de webhook factice : verifyWebhook() refuse tout, pour
 * qu'un appel à /api/billing/webhook/fake ne puisse jamais activer un abonnement.
 */
class FakePaymentService implements PaymentProvider
{
    public function createCheckout(SubscriptionPayment $payment, Agency $agency): array
    {
        return [
            // Chemin du site (le front y navigue lui-même, quel que soit son port).
            'url'   => "/agency/abonnement/paiement-test/{$payment->reference}",
            'token' => 'fake_' . $payment->reference,
        ];
    }

    public function verifyWebhook(array $payload): bool
    {
        // Aucun webhook en mode factice : la confirmation passe par l'écran de test.
        return false;
    }

    public function parseWebhook(array $payload): array
    {
        return [
            'reference'    => null,
            'paid'         => false,
            'provider_ref' => null,
            'status'       => null,
            'amount'       => null,
        ];
    }

    /**
     * Pas de réconfirmation en mode factice (aucun serveur distant à interroger).
     */
    public function reconfirm(?string $providerToken): ?array
    {
        return null;
    }
}
