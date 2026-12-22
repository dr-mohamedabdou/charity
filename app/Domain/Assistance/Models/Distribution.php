<?php

namespace App\Domain\Assistance\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** One actual handover. It never changes, but can be reversed once. */
class Distribution extends RequestRecord
{
    /** Set by PostgreSQL. */
    public const CREATED_AT = null;

    protected $table = 'assistance_distributions';

    protected $hidden = ['tenant_id', 'request'];

    protected function casts(): array
    {
        return ['distributed_on' => 'date:Y-m-d', 'created_at' => 'datetime', 'reversed_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(DistributionItem::class);
    }
}
