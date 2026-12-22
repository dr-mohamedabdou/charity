<?php

namespace App\Domain\Approvals\Models;

use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A draft until published. PostgreSQL refuses changes after that. */
class ApprovalWorkflowVersion extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['*'];

    protected $hidden = ['tenant_id'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }

    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalWorkflowStep::class, 'workflow_version_id')->orderBy('step_order');
    }
}
