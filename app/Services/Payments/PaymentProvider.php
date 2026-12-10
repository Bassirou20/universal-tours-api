<?php

namespace App\Services\Payments;

use App\Models\Agency;
use App\Models\SubscriptionPayment;

/**
 * Contrat commun à tous les fournisseurs de paiement d'abonnement.
 */
interface PaymentProvider
{
    /**
     * Crée une intention de paiement chez le provider et renvoie l'URL de
     * redirection + un token/référence côté provider.
     *
     * @return array{url:string, token:string}
     */
    public function createCheckout(SubscriptionPayment $payment, Agency $agency): array;

    /**
     * Vérifie l'authenticité d'un payload de webhook (signature/hash).
     */
    public function verifyWebhook(array $payload): bool;

    /**
     * Normalise un payload de webhook.
     *
     * `amount` (quand le provider le fournit) permet de vérifier côté serveur
     * que le montant réellement payé correspond au montant attendu — défense
     * contre une confirmation falsifiée à un montant inférieur.
     *
     * @return array{reference:?string, paid:bool, provider_ref:?string, status:?string, amount:?int}
     */
    public function parseWebhook(array $payload): array;

    /**
     * Réconfirmation serveur (optionnelle) : interroge directement le provider
     * pour obtenir le statut AUTORITATIF d'un paiement à partir de son token
     * provider, plutôt que de faire confiance au seul payload du webhook.
     *
     * Renvoie un tableau normalisé identique à parseWebhook, ou null si le
     * provider ne supporte pas la réconfirmation ou n'a pas pu répondre — auquel
     * cas l'appelant retombe sur le payload du webhook (déjà vérifié par hash).
     *
     * @return array{reference:?string, paid:bool, provider_ref:?string, status:?string, amount:?int}|null
     */
    public function reconfirm(?string $providerToken): ?array;
}
