<?php

namespace App\Domain\Tenancy\Jobs;

use App\Domain\Tenancy\TenantDatabaseContext;
use Closure;

/**
 * Job middleware that runs a queued job in its tenant's context. Queued jobs
 * inherit nothing from the request that dispatched them, so each must name its tenant:
 *
 *     public function middleware(): array
 *     {
 *         return [new RunForTenant($this->tenantId)];
 *     }
 */
class RunForTenant
{
    public function __construct(private readonly string $tenantId) {}

    public function handle(object $job, Closure $next): void
    {
        app(TenantDatabaseContext::class)->run($this->tenantId, fn () => $next($job));
    }
}
