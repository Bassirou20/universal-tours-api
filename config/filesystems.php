<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application. Just store away!
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Here you may configure as many filesystem "disks" as you wish, and you
    | may even configure multiple disks of the same driver. Defaults have
    | been set up for each driver as an example of the required values.
    |
    | Supported Drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app'),
            'throw' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
        ],

        // Copies de sécurité hors du serveur (Backblaze B2 ou tout hébergeur compatible S3).
        // Ce disque sert quand SAUVEGARDE_DISQUE=sauvegarde ; voir DEPLOIEMENT.md.
        'sauvegarde' => [
            'driver' => 's3',
            'key' => env('SAUVEGARDE_CLE_ID'),
            'secret' => env('SAUVEGARDE_CLE'),
            'bucket' => env('SAUVEGARDE_BUCKET'),
            'endpoint' => env('SAUVEGARDE_ENDPOINT'),
            // https://s3.eu-central-003.backblazeb2.com : la région est dans l'adresse
            'region' => preg_match('#//s3\.([a-z0-9-]+)\.#', (string) env('SAUVEGARDE_ENDPOINT'), $m) ? $m[1] : 'us-east-1',
            'use_path_style_endpoint' => true,
            // Les en-têtes de contrôle récents d'Amazon sont refusés par d'autres hébergeurs
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'http' => ['connect_timeout' => 15, 'timeout' => 600],
            'visibility' => 'private',
            'throw' => true,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
