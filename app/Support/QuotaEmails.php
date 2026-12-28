<?php

namespace App\Support;

use App\Models\Agency;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Nombre d'e-mails qu'une agence peut envoyer à ses clients en 24 heures. Sans cette limite,
 * une fausse agence en essai gratuit pourrait se servir d'Hironda pour envoyer du spam, et les
 * vrais messages de toutes les agences finiraient dans les indésirables.
 */
class QuotaEmails
{
    public const ESSAI = 40;

    public const ABONNE = 300;

    /** Compte un e-mail de plus, ou refuse (429) en disant pourquoi. */
    public static function prendre(Agency $agence): void
    {
        $max = $agence->plan === Agency::PLAN_TRIAL ? self::ESSAI : self::ABONNE;
        $cle = "emails-clients:{$agence->id}";
        if (RateLimiter::tooManyAttempts($cle, $max)) {
            throw new HttpResponseException(response()->json([
                'code' => 'quota_emails',
                'message' => "Votre agence a déjà envoyé {$max} e-mails à ses clients en 24 heures : c'est la limite. Envoyez ce message sur WhatsApp, ou réessayez demain.",
            ], 429));
        }
        RateLimiter::hit($cle, 86400);
    }
}
