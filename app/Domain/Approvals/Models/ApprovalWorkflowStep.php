<?php

namespace App\Domain\Approvals\Models;

use App\Domain\Identity\Models\Role;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One decision, taken by one person who has the role. */
class ApprovalWorkflowStep extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $hidden = ['tenant_id', 'created_at'];

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
