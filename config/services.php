<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    |--------------------------------------------------------------------------
    | PayDunya — agrégateur de paiement (Wave, Orange Money, carte) zone CFA
    |--------------------------------------------------------------------------
    | mode : 'test' (sandbox) ou 'live'. En test, seul master_key + token sont
    | réellement requis côté sandbox PayDunya.
    */
    'paydunya' => [
        'mode'        => env('PAYDUNYA_MODE', 'test'),
        'master_key'  => env('PAYDUNYA_MASTER_KEY'),
        'private_key' => env('PAYDUNYA_PRIVATE_KEY'),
        'public_key'  => env('PAYDUNYA_PUBLIC_KEY'),
        'token'       => env('PAYDUNYA_TOKEN'),
        // URL de l'app (front) vers laquelle PayDunya renvoie l'utilisateur
        'return_url'  => env('PAYDUNYA_RETURN_URL', env('APP_FRONTEND_URL', 'http://localhost:5173') . '/agency/abonnement'),
        'cancel_url'  => env('PAYDUNYA_CANCEL_URL', env('APP_FRONTEND_URL', 'http://localhost:5173') . '/agency/abonnement'),
        // URL publique de webhook (PayDunya appelle ici à la confirmation)
        'callback_url'=> env('PAYDUNYA_CALLBACK_URL', env('APP_URL', 'http://localhost:8000') . '/api/billing/webhook/paydunya'),
        'store_name'  => env('PAYDUNYA_STORE_NAME', 'Hironda'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Plateforme (alertes internes Hironda)
    |--------------------------------------------------------------------------
    | alert_email : adresse supplémentaire qui reçoit les alertes plateforme
    | (nouvel abonné, etc.) en plus des super_admins. Laissez vide pour
    | n'alerter que les super_admins.
    */
    'platform' => [
        'alert_email' => env('PLATFORM_ALERT_EMAIL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Connexion avec Google
    |--------------------------------------------------------------------------
    | client_id : identifiant du client OAuth « Application Web » créé dans
    | Google Cloud (le même que VITE_GOOGLE_CLIENT_ID côté front). Vide : la
    | connexion avec Google est refusée et le bouton n'apparaît pas.
    */
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
    ],

];
