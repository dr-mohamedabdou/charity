<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Tenancy\Exceptions\TenantContextViolation;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** For every model whose table has a tenant_id. Row-level security is the backstop, not this. */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::saving(function (Model $model): void {
            $tenantId = app(TenantContext::class)->id()
                ?? throw new TenantContextViolation('Tenant-owned records cannot be saved without a tenant context.');

            $model->tenant_id ??= $tenantId;

            if ($model->tenant_id !== $tenantId) {
                throw new TenantContextViolation('The record belongs to a different tenant.');
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
