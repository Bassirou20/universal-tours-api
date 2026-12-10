<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

trait CreatesApplication
{
    private static bool $migree = false;

    /**
     * Creates the application.
     */
    public function createApplication(): Application
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        // Garde-fou : les tests n'écrivent jamais dans la base de travail
        $base = (string) $app['config']->get('database.connections.mysql.database');
        if (! str_contains($base, 'test')) {
            throw new \RuntimeException("Tests refusés sur la base « {$base} » : lancez « php artisan tests:preparer-base » puis les tests (phpunit.xml utilise universal_tours_test).");
        }
        // La base des tests suit les nouvelles migrations, une fois par lancement
        if (! self::$migree) {
            self::$migree = true;
            \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
        }

        return $app;
    }
}
