<?php

namespace App\Providers;

// use Illuminate\Support\Facades\Gate;
use App\Models\ClientAvoir;
use App\Policies\ClientAvoirPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        ClientAvoir::class => ClientAvoirPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        //
    }
}
