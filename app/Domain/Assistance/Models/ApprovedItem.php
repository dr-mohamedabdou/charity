<?php

namespace App\Domain\Assistance\Models;

use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How much of an item was approved. PostgreSQL keeps count of how much of that is allocated. */
class ApprovedItem extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $table = 'assistance_approved_items';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['requested_quantity' => 'decimal:2', 'approved_quantity' => 'decimal:2', 'allocated_quantity' => 'decimal:2'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(AssistanceRequestItem::class, 'request_item_id');
    }
}
