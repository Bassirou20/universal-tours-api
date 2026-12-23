<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // Les sites autorisés à appeler l'API, séparés par des virgules. En local : tous.
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', env('APP_ENV') === 'production' ? '' : '*'))))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    // Le site lit le nom des PDF (« Facture FAC-… - client.pdf ») pour les enregistrer sous ce nom
    'exposed_headers' => ['Content-Disposition'],

    // Le navigateur garde 2 heures (le maximum de Chrome) la permission d'appeler l'API.
    // Avec 0, chaque appel du site partait deux fois (demande de permission, puis l'appel).
    'max_age' => 7200,

    // Le cookie de connexion voyage entre le site et l'API (même domaine)
    'supports_credentials' => true,

];
