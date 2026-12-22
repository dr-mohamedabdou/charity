<?php

namespace App\Domain\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Limits queries to the current tenant, and matches nothing when there is none. */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        // Resolved on every call: models keep one scope instance for the life of
        // the process, which can outlive a request.
        $tenantId = app(TenantContext::class)->id();

        if ($tenantId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where($model->qualifyColumn('tenant_id'), $tenantId);
    }
}
