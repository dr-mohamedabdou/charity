<?php

namespace App\Domain\Assistance\Services;

use App\Domain\Approvals\ApprovalStatus;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Models\ApprovalWorkflow;
use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Assistance\Models\AssistanceRequestItem;
use App\Domain\Assistance\Models\AssistanceRequestRevision;
use App\Domain\Assistance\Models\RequestEditor;
use App\Domain\Assistance\Quantity;
use App\Domain\Assistance\RequestStatus;
use App\Domain\Identity\Models\User;
use App\Domain\SocialAssessment\Models\AssistanceType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Starting, editing, submitting and withdrawing requests. Deciding on them is ApprovalService's work. */
class AssistanceRequestService extends RequestService
{
    private const CONFLICT = ['assistance_type_id', 'There is already an undecided request of this type for this family or beneficiary.'];

    public function create(User $actor, array $attributes): AssistanceRequest
    {
        return $this->transaction(function () use ($actor, $attributes) {
            $subject = $this->subjectFrom($actor, 'assistance_requests.create', $attributes);
            $data = Validator::make($attributes, ['assistance_type_id' => ['required', 'uuid'], ...$this->contentRules()])->validate();

            $type = AssistanceType::whereKey($data['assistance_type_id'])->sharedLock()->first();
            $this->ensure($type?->is_active === true && $type->applies_to->accepts($subject), 'assistance_type_id',
                'Choose an active type of support that is meant for this family or beneficiary.');

            $request = new AssistanceRequest;
            $this->saveFor($subject, $request, [
                'assistance_type_id' => $type->id,
                'assistance_type_name' => $type->name,
                'priority' => $data['priority'] ?? 'normal',
                'created_by_user_id' => $actor->id,
            ]);
            $this->writeRevision($this->newRevision($request, 1), $data);
            $this->record('assistance_request.created', $actor, $request, ['assistance_type_id' => $type->id]);

            return $request;
        }, ...self::CONFLICT);
    }

    public function update(User $actor, AssistanceRequest $request, array $attributes): AssistanceRequest
    {
        return $this->transaction(function () use ($actor, $request, $attributes) {
            $request = $this->lockRequest($actor, 'assistance_requests.create', $request, [RequestStatus::Draft, RequestStatus::Returned]);
            $data = Validator::make($attributes, $this->contentRules())->validate();

            if (isset($data['priority'])) {
                $request->forceFill(['priority' => $data['priority']])->save();
            }

            $this->writeRevision($request->latestRevision(), $data);

            if ($request->editors()->where('user_id', $actor->id)->doesntExist()) {
                (new RequestEditor)->forceFill(['assistance_request_id' => $request->id, 'user_id' => $actor->id])->save();
            }

            $this->record('assistance_request.updated', $actor, $request, ['fields' => array_keys($data)]);

            return $request;
        }, ...self::CONFLICT);
    }

    /** Fixes what is asked and starts a round of approval at the first step. */
    public function submit(User $actor, AssistanceRequest $request): AssistanceRequest
    {
        return $this->transaction(function () use ($actor, $request) {
            $request = $this->lockRequest($actor, 'assistance_requests.submit', $request, [RequestStatus::Draft, RequestStatus::Returned]);
            $type = $request->assistanceType()->sharedLock()->firstOrFail();
            $this->ensure($type->is_active && $type->applies_to->accepts($request->subject()), 'assistance_type_id',
                'This type of support is no longer available for this family or beneficiary.');

            $revision = $request->latestRevision();
            $this->ensure($revision->items()->exists(), 'items', 'Add at least one item.');
            $this->ensure($revision->reason !== null, 'reason', 'Give the reason for the request.');
            $decision = $this->requireEligibility($request, $type);

            $version = $this->workflowFor($type)?->publishedVersion();
            $this->ensure($version !== null, 'workflow', 'No approval workflow is published for this type of support.');

            $revision->forceFill(['eligibility_decision_id' => $decision?->id, 'submitted_at' => now(), 'submitted_by_user_id' => $actor->id])->save();
            (new ApprovalRequest)->forceFill([
                'assistance_request_id' => $request->id,
                'revision_id' => $revision->id,
                'workflow_version_id' => $version->id,
                'current_step_id' => $version->steps()->firstOrFail()->id,
                'submitted_by_user_id' => $actor->id,
            ])->save();
            $this->setStatus($request, RequestStatus::InReview, ['request_number' => $request->request_number ?? $this->nextNumber($request)]);
            $this->record('assistance_request.submitted', $actor, $request, [
                'revision' => $revision->revision_number, 'workflow_version_id' => $version->id, 'eligibility_decision_id' => $decision?->id,
            ]);

            return $request;
        }, 'status', 'The request was changed by someone else. Reload and try again.');
    }

    /** Possible until a decision is final, even if the subject has been archived. */
    public function withdraw(User $actor, AssistanceRequest $request): AssistanceRequest
    {
        return $this->transaction(function () use ($actor, $request) {
            $request = $this->lockRequest($actor, 'assistance_requests.submit', $request,
                [RequestStatus::Draft, RequestStatus::InReview, RequestStatus::Returned], allowArchived: true);

            $request->approvals()->where('status', ApprovalStatus::InProgress)->first()?->finish(ApprovalStatus::Cancelled);
            $this->setStatus($request, RequestStatus::Withdrawn);
            $this->record('assistance_request.withdrawn', $actor, $request);

            return $request;
        }, 'status', 'The request was changed by someone else. Reload and try again.');
    }

    /** An editable copy of what was asked before. */
    public function reopen(AssistanceRequest $request): void
    {
        $previous = $request->latestRevision();

        $this->writeRevision($this->newRevision($request, $previous->revision_number + 1), [
            ...$previous->only('reason', 'notes'),
            'items' => $previous->items->map->only('kind', 'description', 'quantity', 'unit', 'estimated_unit_value')->all(),
        ]);
    }

    private function newRevision(AssistanceRequest $request, int $number): AssistanceRequestRevision
    {
        return (new AssistanceRequestRevision)->forceFill([
            'assistance_request_id' => $request->id,
            ...$request->only('assistance_type_id', 'family_id', 'beneficiary_id'),
            'revision_number' => $number,
        ]);
    }

    /** Items are replaced as a whole. */
    private function writeRevision(AssistanceRequestRevision $revision, array $data): void
    {
        $revision->forceFill(array_intersect_key($data, ['reason' => 1, 'notes' => 1]))->save();

        if (! isset($data['items'])) {
            return;
        }

        $revision->items()->delete();

        foreach (array_values($data['items']) as $i => $item) {
            $isMoney = $item['kind'] === AssistanceRequestItem::MONEY;
            (new AssistanceRequestItem)->forceFill([
                'revision_id' => $revision->id,
                'line_number' => $i + 1,
                'kind' => $item['kind'],
                'description' => $item['description'] ?? null,
                'quantity' => $item['quantity'],
                'unit' => $isMoney ? $this->context->current()->currency_code : $item['unit'],
                'estimated_unit_value' => $isMoney ? null : $item['estimated_unit_value'] ?? null,
            ])->save();
        }
    }

    private function contentRules(): array
    {
        return [
            'priority' => ['sometimes', 'required', Rule::in(['normal', 'urgent'])],
            'reason' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['sometimes', 'array', 'list', 'max:50'],
            'items.*.kind' => ['required', Rule::in([AssistanceRequestItem::MONEY, AssistanceRequestItem::IN_KIND])],
            'items.*.description' => ['nullable', 'required_if:items.*.kind,in_kind', 'string', 'max:500'],
            'items.*.quantity' => ['required', ...Quantity::rules()],
            // Money is always in the organization's currency.
            'items.*.unit' => ['nullable', 'required_if:items.*.kind,in_kind', 'prohibited_if:items.*.kind,money', 'string', 'max:30'],
            'items.*.estimated_unit_value' => ['nullable', 'prohibited_if:items.*.kind,money', ...Quantity::rules('0')],
        ];
    }

    /** The workflow for this type or, without one, the organization's default. */
    private function workflowFor(AssistanceType $type): ?ApprovalWorkflow
    {
        $active = fn () => ApprovalWorkflow::where('is_active', true)->sharedLock();

        return $active()->where('assistance_type_id', $type->id)->first() ?? $active()->whereNull('assistance_type_id')->first();
    }

    /** The lock is held until the end of the request, so numbers neither repeat nor skip. */
    private function nextNumber(AssistanceRequest $request): int
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["assistance_request_number:{$request->tenant_id}"]);

        return (int) AssistanceRequest::max('request_number') + 1;
    }
}
