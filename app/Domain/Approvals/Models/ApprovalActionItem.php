<?php

namespace App\Domain\Approvals\Models;

use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A quantity that an approver lowered. */
class ApprovalActionItem extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['previous_quantity' => 'decimal:2', 'quantity' => 'decimal:2'];
    }
}
