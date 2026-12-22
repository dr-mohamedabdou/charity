<?php

namespace App\Domain\SocialAssessment\Models;

use App\Domain\SocialAssessment\EligibilityStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** Decisions are only ever added. The one with the highest number for a subject and type is the latest. */
class EligibilityDecision extends SubjectRecord
{
    public const UPDATED_AT = null;

    protected $table = 'eligibility_history';

    protected $hidden = ['tenant_id', 'family', 'beneficiary'];

    protected function casts(): array
    {
        return [
            'status' => EligibilityStatus::class,
            'effective_from' => 'date:Y-m-d',
            'expires_at' => 'date:Y-m-d',
            'decided_on' => 'date:Y-m-d',
        ];
    }

    /** The last day counts. */
    public function hasExpiredBy(string $date): bool
    {
        return $this->expires_at !== null && $this->expires_at->toDateString() < $date;
    }

    /** The latest decision for each subject and type, unless it has expired. */
    public function scopeCurrentOn(Builder $query, string $date): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', $date))
            ->whereNotExists(fn (QueryBuilder $later) => $later->from('eligibility_history as later')
                ->whereColumn('later.tenant_id', 'eligibility_history.tenant_id')
                ->whereColumn('later.assistance_type_id', 'eligibility_history.assistance_type_id')
                ->whereColumn('later.decision_number', '>', 'eligibility_history.decision_number')
                ->where(fn (QueryBuilder $same) => $same
                    ->whereColumn('later.family_id', 'eligibility_history.family_id')
                    ->orWhereColumn('later.beneficiary_id', 'eligibility_history.beneficiary_id')));
    }
}
