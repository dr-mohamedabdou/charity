<?php

namespace App\Domain\Assistance\Services;

use App\Domain\Approvals\ApprovalDecision;
use App\Domain\Approvals\ApprovalStatus;
use App\Domain\Approvals\Models\ApprovalAction;
use App\Domain\Approvals\Models\ApprovalActionItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Models\ApprovalWorkflowStep;
use App\Domain\Approvals\Services\ApprovalWorkflowService;
use App\Domain\Assistance\Models\ApprovedItem;
use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Assistance\Models\AssistanceRequestItem;
use App\Domain\Assistance\Quantity;
use App\Domain\Assistance\RequestStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Decisions on requests, step by step. */
class ApprovalService extends RequestService
{
    public function __construct(AccessControl $access, TenantContext $context, SecurityLog $log, private readonly AssistanceRequestService $requests)
    {
        parent::__construct($access, $context, $log);
    }

    /** Requests waiting for a decision that this user may take. */
    public function pendingFor(User $user): Builder
    {
        return AssistanceRequest::where('status', RequestStatus::InReview)->notWrittenBy($user)->whereHas('approvals', fn (Builder $approval) => $approval
            ->where('status', ApprovalStatus::InProgress)
            ->whereHas('currentStep', fn (Builder $step) => $step->whereIn('role_id', $this->access->activeRoleIds($user)))
            ->whereDoesntHave('actions', fn (Builder $action) => $action->where('actor_user_id', $user->id)));
    }

    /** The step is named, so that nobody decides on a step they have not seen. */
    public function decide(User $actor, AssistanceRequest $request, ApprovalDecision $decision, array $attributes): AssistanceRequest
    {
        return $this->transaction(function () use ($actor, $request, $decision, $attributes) {
            $approves = $decision === ApprovalDecision::Approve;
            // Support for an archived subject can be refused, but not approved.
            $request = $this->lockRequest($actor, ApprovalWorkflowService::APPROVE, $request, [RequestStatus::InReview], allowArchived: ! $approves);
            $approval = $request->approvals()->where('status', ApprovalStatus::InProgress)->lockForUpdate()->firstOrFail();
            $step = $approval->currentStep;
            Validator::make($attributes, ['step_id' => ['required', Rule::in([$step->id])]],
                ['step_id.in' => 'The request has moved to another step. Reload and try again.'])->validate();
            $this->authorizeStep($actor, $approval, $step);

            $data = Validator::make($attributes, [
                'comment' => [$approves ? 'nullable' : 'required', 'string', 'max:5000'],
                'items' => [$approves ? 'nullable' : 'prohibited', 'array', 'list'],
                'items.*.item_id' => ['required', 'uuid', 'distinct:ignore_case'],
                'items.*.quantity' => ['required', ...Quantity::rules('0')],
            ])->validate();

            $quantities = $this->quantities($approval);
            $lowered = $this->lowered($quantities, $data['items'] ?? []);

            $action = new ApprovalAction;
            $action->forceFill([
                'approval_request_id' => $approval->id,
                ...$approval->only('workflow_version_id', 'submitted_by_user_id'),
                'step_id' => $step->id,
                'actor_user_id' => $actor->id,
                'action' => $decision,
                'comment' => $data['comment'] ?? null,
            ])->save();

            foreach ($lowered as $itemId => $quantity) {
                (new ApprovalActionItem)->forceFill([
                    'approval_action_id' => $action->id, 'request_item_id' => $itemId,
                    'previous_quantity' => Quantity::format($quantities[$itemId]), 'quantity' => Quantity::format($quantity),
                ])->save();
                $quantities[$itemId] = $quantity;
            }

            match ($decision) {
                ApprovalDecision::Approve => $this->advance($request, $approval, $step, $quantities),
                ApprovalDecision::Reject => $this->finish($request, $approval, ApprovalStatus::Rejected, RequestStatus::Rejected),
                ApprovalDecision::Return => $this->returnForChanges($request, $approval),
            };
            $this->record('assistance_request.step_decided', $actor, $request, [
                'approval_request_id' => $approval->id, 'step_id' => $step->id, 'action' => $decision->value,
                'lowered_items' => count($lowered), 'after' => ['status' => $request->status->value],
            ]);

            return $request;
        }, 'step_id', 'Someone else has already decided this step. Reload and try again.');
    }

    private function authorizeStep(User $actor, ApprovalRequest $approval, ApprovalWorkflowStep $step): void
    {
        $message = match (true) {
            ! in_array($step->role_id, $this->access->activeRoleIds($actor), true) => 'This step belongs to another role.',
            AssistanceRequest::whereKey($approval->assistance_request_id)->notWrittenBy($actor)->doesntExist() => 'You cannot decide on a request that you wrote, edited or submitted.',
            $approval->actions()->where('actor_user_id', $actor->id)->exists() => 'You have already decided a step of this request.',
            default => null,
        };

        if ($message !== null) {
            throw new AuthorizationException($message);
        }
    }

    private function advance(AssistanceRequest $request, ApprovalRequest $approval, ApprovalWorkflowStep $step, Collection $quantities): void
    {
        $this->ensure($quantities->sum() > 0, 'items', 'Nothing would be left. Reject the request instead.');
        $next = ApprovalWorkflowStep::where('workflow_version_id', $approval->workflow_version_id)
            ->where('step_order', '>', $step->step_order)->orderBy('step_order')->first();

        if ($next !== null) {
            $approval->forceFill(['current_step_id' => $next->id])->save();

            return;
        }

        $this->requireEligibility($request, $request->assistanceType);
        $this->finish($request, $approval, ApprovalStatus::Approved, RequestStatus::Approved);

        foreach (AssistanceRequestItem::where('revision_id', $approval->revision_id)->get() as $item) {
            (new ApprovedItem)->forceFill([
                'assistance_request_id' => $request->id,
                'revision_id' => $approval->revision_id,
                'approval_request_id' => $approval->id,
                'request_item_id' => $item->id,
                'requested_quantity' => $item->quantity,
                'approved_quantity' => Quantity::format($quantities[$item->id]),
            ])->save();
        }
    }

    private function returnForChanges(AssistanceRequest $request, ApprovalRequest $approval): void
    {
        $this->finish($request, $approval, ApprovalStatus::Returned, RequestStatus::Returned);
        $this->requests->reopen($request);
    }

    private function finish(AssistanceRequest $request, ApprovalRequest $approval, ApprovalStatus $outcome, RequestStatus $status): void
    {
        $approval->finish($outcome);
        $this->setStatus($request, $status);
    }

    /** @return Collection<string, int> Hundredths by item, after what earlier approvers lowered. */
    private function quantities(ApprovalRequest $approval): Collection
    {
        $quantities = AssistanceRequestItem::where('revision_id', $approval->revision_id)->pluck('quantity', 'id');
        // Quantities only go down, so the lowest is the latest.
        $lowered = ApprovalActionItem::whereIn('approval_action_id', $approval->actions()->select('id'))
            ->groupBy('request_item_id')->selectRaw('request_item_id, min(quantity) as lowest')->pluck('lowest', 'request_item_id');

        return $quantities->merge($lowered)->map(fn (string $quantity) => Quantity::hundredths($quantity));
    }

    /** @return array<string, int> Only the items that change. */
    private function lowered(Collection $quantities, array $items): array
    {
        $lowered = [];

        foreach ($items as $i => ['item_id' => $id, 'quantity' => $quantity]) {
            $quantity = Quantity::hundredths($quantity);
            $this->ensure($quantities->has($id), "items.{$i}.item_id", 'Choose an item of this request.');
            $this->ensure($quantity <= $quantities[$id], "items.{$i}.quantity", 'A quantity can be lowered, not raised.');

            if ($quantity < $quantities[$id]) {
                $lowered[$id] = $quantity;
            }
        }

        return $lowered;
    }
}
