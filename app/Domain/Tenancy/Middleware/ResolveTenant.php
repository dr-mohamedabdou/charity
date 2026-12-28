<?php

namespace App\Domain\Tenancy\Middleware;

use App\Domain\Tenancy\Exceptions\TenantAccessDenied;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantDatabaseContext;
use App\Domain\Tenancy\TenantResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenant
{
    public function __construct(
        private readonly TenantResolver $resolver,
        private readonly TenantDatabaseContext $database,
    ) {}

    /** With `tenant:snapshot`, the whole request reads one moment of the database and writes nothing. */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        return $this->database->run(
            $this->resolver->resolve($request),
            function (Tenant $tenant) use ($request, $next): Response {
                $this->ensureUserBelongsTo($tenant, $request);

                return $next($request);
            },
            // Laravel has already turned exceptions into responses by this point,
            // so a failed request returns normally and must be detected here.
            fn (Response $response): bool => $response->isServerError()
                || ($response->exception ?? null) !== null,
            $mode === 'snapshot',
        );
    }

    /** There is no login before Milestone 2; this refuses mismatches as soon as there is. */
    private function ensureUserBelongsTo(Tenant $tenant, Request $request): void
    {
        $user = $request->user();

        if ($user !== null && ($user->tenant_id ?? null) !== $tenant->id) {
            throw new TenantAccessDenied;
        }
    }
}
