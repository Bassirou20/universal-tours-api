<?php

namespace Tests\Feature;

use App\Support\AlerteErreur;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Santé, alerte d'erreur et vérification de la configuration. */
class ProductionTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function the_health_check_answers_without_login_and_says_nothing_private(): void
    {
        $r = $this->getJson('/api/sante')->assertOk()->assertExactJson(['ok' => true, 'base' => true]);
        $this->assertNotNull($r->headers->get('X-Content-Type-Options'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function an_unexpected_error_alerts_once_in_production_only(): void
    {
        config(['services.platform.alert_email' => 'alerte@test.local']);
        // Une seule alerte, et seulement en production
        config(['mail.default' => 'array']);
        $envois = 0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function () use (&$envois) {
            $envois++;
        });
        AlerteErreur::signaler(new \RuntimeException('local'));
        $this->assertSame(0, $envois);

        $this->app['env'] = 'production';
        try {
            $e = new \RuntimeException('boum');
            AlerteErreur::signaler($e);
            AlerteErreur::signaler($e);
            $this->assertSame(1, $envois);
        } finally {
            $this->app['env'] = 'testing';
            \Illuminate\Support\Facades\Cache::forget('alerte-erreur:' . sha1(get_class($e) . $e->getFile() . $e->getLine()));
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_production_check_lists_what_is_missing(): void
    {
        $code = Artisan::call('production:verifier');
        $sortie = Artisan::output();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('APP_ENV=production', $sortie);
        $this->assertStringContainsString('schedule:run', $sortie);
    }
}
