<?php

namespace App\Domain\Assistance\Services;

use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Assistance\RequestStatus;
use App\Domain\Identity\Models\User;
use App\Domain\SocialAssessment\EligibilityStatus;
use App\Domain\SocialAssessment\Models\AssistanceType;
use App\Domain\SocialAssessment\Models\EligibilityDecision;
use App\Domain\SocialAssessment\Services\SubjectRecordService;

/**
 * Work on an assistance request. The subject is locked first, then the request, so that work on
 * it, a family move and a new eligibility decision all wait for each other.
 */
abstract class RequestService extends SubjectRecordService
{
    /** Checks the permission in the subject's present branch, and that the request is in one of the statuses. */
    protected function lockRequest(User $actor, string $permission, AssistanceRequest $request, array $statuses, bool $allowArchived = false): AssistanceRequest
    {
        $this->lockSubject($actor, $permission, $request->subject(), $allowArchived);
        // Null for a rejected or withdrawn request, which PostgreSQL protects from changes.
        $locked = AssistanceRequest::whereKey($request->id)->lockForUpdate()->first();
        $this->ensure(in_array($locked?->status, $statuses, true), 'status', 'This is not possible for a request with this status.');

        return $locked;
    }

    protected function setStatus(AssistanceRequest $request, RequestStatus $status, array $attributes = []): void
    {
        $request->forceFill(['status' => $status, ...$attributes])->save();
    }

    /** The current decision that lets a request go ahead, or null if the type of support needs none. */
    protected function requireEligibility(AssistanceRequest $request, AssistanceType $type): ?EligibilityDecision
    {
        if (! $type->requires_eligibility) {
            return null;
        }

        $decision = $this->latestDecision($request);
        $this->ensure($decision?->status === EligibilityStatus::Eligible && ! $decision->hasExpiredBy($this->today()),
            'eligibility', 'A current decision that this family or beneficiary is eligible is needed.');
        $this->ensure(! $type->requires_assessment || $decision->social_assessment_id !== null,
            'eligibility', 'The eligibility decision must be based on a completed social assessment.');

        return $decision;
    }

    /** After approval an expired decision is no obstacle, but a decision against the subject is. */
    protected function ensureNotRefused(AssistanceRequest $request): void
    {
        $this->ensure(! $request->assistanceType->requires_eligibility
            || in_array($this->latestDecision($request)?->status, [null, EligibilityStatus::Eligible], true),
            'eligibility', 'This family or beneficiary is no longer eligible.');
    }

    private function latestDecision(AssistanceRequest $request): ?EligibilityDecision
    {
        return EligibilityDecision::about($request->subject())->where('assistance_type_id', $request->assistance_type_id)
            ->orderByDesc('decision_number')->first();
    }
}
