<?php

namespace App\Domain\Tenancy;

use App\Domain\Tenancy\Exceptions\TenantInactive;
use App\Domain\Tenancy\Exceptions\TenantNotResolved;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;

/**
 * Finds the tenant addressed by a request from its subdomain.
 *
 * This selects a tenant; it does not prove that the caller belongs to it.
 */
class TenantResolver
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly ?string $baseDomain,
    ) {}

    /**
     * @return string The ID of an active tenant.
     *
     * @throws TenantNotResolved
     * @throws TenantInactive
     */
    public function resolve(Request $request): string
    {
        $slug = $this->slugFromHost($request->getHost()) ?? throw new TenantNotResolved;

        // No tenant context exists yet, so row-level security hides the tenants
        // table. This function is the only way through, one exact slug at a time.
        $tenant = $this->database->connection()->selectOne(
            'select id, status from public.resolve_tenant_by_slug(?)',
            [$slug],
        ) ?? throw new TenantNotResolved;

        if ($tenant->status !== TenantStatus::Active->value) {
            throw new TenantInactive;
        }

        return $tenant->id;
    }

    private function slugFromHost(string $host): ?string
    {
        if (blank($this->baseDomain)) {
            return null;
        }

        $pattern = '/\A([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)\.'.preg_quote(strtolower($this->baseDomain), '/').'\z/';

        return preg_match($pattern, $host, $matches) === 1 ? $matches[1] : null;
    }
}
