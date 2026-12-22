<?php

namespace App\Domain\Approvals\Models;

use App\Domain\Approvals\ApprovalDecision;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One approver's decision. Never changed. */
class ApprovalAction extends Model
{
    use BelongsToTenant, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['action' => ApprovalDecision::class];
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(ApprovalWorkflowStep::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ApprovalActionItem::class);
    }
}
