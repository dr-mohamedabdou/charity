<?php

namespace App\Domain\SocialAssessment\Services;

use App\Domain\Identity\Models\User;
use App\Domain\SocialAssessment\AssessmentStatus;
use App\Domain\SocialAssessment\EligibilityStatus;
use App\Domain\SocialAssessment\Models\AssistanceType;
use App\Domain\SocialAssessment\Models\EligibilityDecision;
use App\Domain\SocialAssessment\Models\SocialAssessment;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Eligibility for one type of support. A new decision takes over from the last; none is ever changed. */
class EligibilityService extends SubjectRecordService
{
    public function decide(User $actor, array $attributes): EligibilityDecision
    {
        return $this->transaction(function () use ($actor, $attributes) {
            $subject = $this->subjectFrom($actor, 'eligibility.record', $attributes);
            $data = Validator::make($attributes, [
                'assistance_type_id' => ['required', 'uuid'],
                'status' => ['required', Rule::enum(EligibilityStatus::class)],
                'effective_from' => $this->pastDate(),
                'expires_at' => ['nullable', 'date_format:Y-m-d', 'before:2200-01-01'],
                'decided_on' => $this->pastDate(),
                'rationale' => ['required', 'string', 'max:5000'],
                'social_assessment_id' => ['nullable', 'uuid'],
            ])->validate();

            $type = AssistanceType::whereKey($data['assistance_type_id'])->sharedLock()->first();
            $this->ensure($type?->is_active === true && $type->applies_to->accepts($subject), 'assistance_type_id',
                'Choose an active type of support that is meant for this family or beneficiary.');

            $assessmentId = $data['social_assessment_id'] ?? null;
            $this->ensure($assessmentId === null || SocialAssessment::about($subject)->whereKey($assessmentId)->where('status', AssessmentStatus::Completed)->exists(),
                'social_assessment_id', 'Choose a completed assessment of the same family or beneficiary.');

            $previous = EligibilityDecision::about($subject)->where('assistance_type_id', $type->id)->orderByDesc('decision_number')->first();
            $from = $data['effective_from'] ?? $this->today();
            $expires = $data['expires_at'] ?? null;

            $this->ensure($previous === null || $from >= $previous->effective_from->toDateString(), 'effective_from',
                'The date must not be before the previous decision took effect.');
            $this->ensure($expires === null || $expires >= $from, 'expires_at', 'The expiry date must not be before the decision takes effect.');
            $this->ensure($data['status'] !== EligibilityStatus::Suspended->value
                || ($previous?->status === EligibilityStatus::Eligible && ! $previous->hasExpiredBy($from)),
                'status', 'Only someone who is currently eligible can be suspended.');

            $decision = new EligibilityDecision;
            $this->saveFor($subject, $decision, [
                'assistance_type_id' => $type->id,
                'assistance_type_name' => $type->name,
                'decision_number' => ($previous->decision_number ?? 0) + 1,
                'status' => $data['status'],
                'effective_from' => $from,
                'expires_at' => $expires,
                'decided_on' => $data['decided_on'] ?? $this->today(),
                'rationale' => $data['rationale'],
                'social_assessment_id' => $assessmentId,
                'decided_by_user_id' => $actor->id,
            ]);
            $this->record('eligibility.decided', $actor, $decision, [
                'assistance_type_id' => $type->id,
                'before' => ['status' => $previous?->status->value],
                'after' => ['status' => $decision->status->value],
            ]);

            return $decision;
        }, 'status', 'Another decision was recorded at the same time. Reload and try again.');
    }
}
