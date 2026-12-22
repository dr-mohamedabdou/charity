<?php

namespace App\Domain\Tenancy;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: Laravel discards these between requests and between queued jobs.
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(TenantDatabaseContext::class);

        $this->app->bind(TenantResolver::class, fn (Application $app) => new TenantResolver(
            $app['db'],
            $app['config']->get('tenancy.base_domain'),
        ));
    }
}
