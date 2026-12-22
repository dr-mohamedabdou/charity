<?php

namespace App\Domain\SocialAssessment\Models;

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Models\ManagedRecord;
use App\Domain\Identity\Contracts\BranchScoped;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A record about exactly one family or one beneficiary.
 *
 * Its branch_id says where it was made and is set by PostgreSQL. Access follows the subject's
 * present branch instead, so that a case history moves with the family or person.
 */
abstract class SubjectRecord extends Model implements BranchScoped
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['*'];

    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }

    public function subject(): ManagedRecord
    {
        return $this->family_id !== null ? $this->family : $this->beneficiary;
    }

    /** @return array{family_id: ?string, beneficiary_id: ?string} */
    public static function subjectKey(ManagedRecord $subject): array
    {
        $isFamily = $subject instanceof Family;

        return ['family_id' => $isFamily ? $subject->id : null, 'beneficiary_id' => $isFamily ? null : $subject->id];
    }

    public function scopeAbout(Builder $query, ManagedRecord $subject): void
    {
        $query->where(array_filter(self::subjectKey($subject)));
    }

    /** Records whose subject is in a branch the user can reach. */
    public function scopeReachableBy(Builder $query, User $user): void
    {
        $reachable = fn (Builder $subject) => app(AccessControl::class)->limitToBranches($subject, $user);

        $query->where(fn (Builder $either) => $either->whereHas('family', $reachable)->orWhereHas('beneficiary', $reachable));
    }

    public function branchId(): ?string
    {
        return $this->subject()->branch_id;
    }

    public function tenantId(): string
    {
        return $this->tenant_id;
    }
}
