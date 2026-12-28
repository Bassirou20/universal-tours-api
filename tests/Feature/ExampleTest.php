<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $response = $this->get('/');

        // L'API n'a pas de page d'accueil : elle renvoie vers le site
        $response->assertRedirect((string) config('app.frontend_url'));
    }
}
