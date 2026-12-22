<?php

namespace App\Domain\Approvals\Models;

use App\Domain\Approvals\ApprovalStatus;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One round of approval for one submission, under the workflow version of that moment. */
class ApprovalRequest extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['status' => ApprovalStatus::class, 'finished_at' => 'datetime'];
    }

    public function currentStep(): BelongsTo
    {
        return $this->belongsTo(ApprovalWorkflowStep::class);
    }

    public function actions(): HasMany
    {
        return $this->hasMany(ApprovalAction::class);
    }

    public function finish(ApprovalStatus $status): void
    {
        $this->forceFill(['status' => $status, 'current_step_id' => null, 'finished_at' => now()])->save();
    }
}
