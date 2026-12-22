<?php

namespace App\Domain\Beneficiaries\Models;

use App\Domain\Beneficiaries\Relationship;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One period in which a beneficiary belonged to a family; active while ended_at is null.
 * Its branch is the family's while active, and stays as it was after that.
 * Change it only through FamilyMembershipService. PostgreSQL refuses changes once it has ended.
 */
class FamilyMember extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['*'];

    protected $hidden = ['tenant_id', 'active_branch_id'];

    protected $attributes = ['is_head' => false];

    protected function casts(): array
    {
        return [
            'relationship' => Relationship::class,
            'is_head' => 'boolean',
            'started_at' => 'date:Y-m-d',
            'ended_at' => 'date:Y-m-d',
        ];
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }
}
