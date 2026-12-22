<?php

namespace App\Domain\Assistance\Models;

use App\Domain\Assistance\Quantity;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Part of an approved item set aside for delivery. PostgreSQL keeps count of what is delivered. */
class Allocation extends RequestRecord
{
    /** Free text, shown only with a permission that needs it. */
    public const SENSITIVE = ['funding_note'];

    protected $table = 'assistance_allocations';

    protected $hidden = ['tenant_id', 'request', ...self::SENSITIVE];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2', 'delivered_quantity' => 'decimal:2', 'released_quantity' => 'decimal:2',
            'planned_on' => 'date:Y-m-d',
        ];
    }

    public function approvedItem(): BelongsTo
    {
        return $this->belongsTo(ApprovedItem::class);
    }

    public function releases(): HasMany
    {
        return $this->hasMany(AllocationRelease::class)->orderBy('created_at');
    }

    /** What can still be delivered or released, in hundredths. */
    public function open(): int
    {
        return Quantity::hundredths($this->quantity) - Quantity::hundredths($this->delivered_quantity) - Quantity::hundredths($this->released_quantity);
    }
}
