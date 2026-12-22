<?php

namespace App\Domain\Beneficiaries\Models;

use App\Domain\Beneficiaries\RecordStatus;
use App\Domain\Identity\Contracts\BranchScoped;
use App\Domain\Tenancy\Models\BelongsToTenant;
use App\Domain\Tenancy\Models\Branch;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What families and beneficiaries share: a managing branch, a status and memberships.
 * The branch and status are not fillable; change them through the services.
 */
abstract class ManagedRecord extends Model implements BranchScoped
{
    use BelongsToTenant, HasUuids;

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return ['status' => RecordStatus::class];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Every membership, past and present. */
    public function memberships(): HasMany
    {
        return $this->hasMany(FamilyMember::class);
    }

    public function isArchived(): bool
    {
        return $this->status === RecordStatus::Archived;
    }

    public function branchId(): ?string
    {
        return $this->branch_id;
    }

    public function tenantId(): string
    {
        return $this->tenant_id;
    }
}
