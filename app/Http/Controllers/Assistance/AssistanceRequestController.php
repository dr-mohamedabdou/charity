<?php

namespace App\Http\Controllers\Assistance;

use App\Domain\Approvals\ApprovalDecision;
use App\Domain\Approvals\Models\ApprovalAction;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Services\ApprovalWorkflowService;
use App\Domain\Assistance\Models\Allocation;
use App\Domain\Assistance\Models\ApprovedItem;
use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Assistance\Models\AssistanceRequestItem;
use App\Domain\Assistance\Models\AssistanceRequestRevision;
use App\Domain\Assistance\Models\RequestClosure;
use App\Domain\Assistance\RequestStatus;
use App\Domain\Assistance\Services\AllocationService;
use App\Domain\Assistance\Services\ApprovalService;
use App\Domain\Assistance\Services\AssistanceRequestService;
use App\Domain\Beneficiaries\Models\FamilyMember;
use App\Http\Controllers\Controller;
use App\Http\Controllers\SocialAssessment\ListsSubjectRecords;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AssistanceRequestController extends Controller
{
    use ListsSubjectRecords;

    public function __construct(private readonly AssistanceRequestService $requests, private readonly ApprovalService $approvals) {}

    public function index(Request $request): LengthAwarePaginator
    {
        return $this->page($request, AssistanceRequest::query(), [
            'status' => [Rule::enum(RequestStatus::class)], 'assistance_type_id' => ['uuid'], 'priority' => [Rule::in(['normal', 'urgent'])],
        ]);
    }

    /** Requests that the user can decide on now. */
    public function pending(Request $request): LengthAwarePaginator
    {
        abort_unless($request->user()->can(ApprovalWorkflowService::APPROVE), 403);

        return $this->page($request, $this->approvals->pendingFor($request->user()), ['assistance_type_id' => ['uuid'], 'priority' => [Rule::in(['normal', 'urgent'])]]);
    }

    public function show(Request $request, AssistanceRequest $assistanceRequest): array
    {
        return $this->present($request, $assistanceRequest);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->present($request, $this->requests->create($request->user(), $request->all())), 201);
    }

    public function update(Request $request, AssistanceRequest $assistanceRequest): array
    {
        return $this->present($request, $this->requests->update($request->user(), $assistanceRequest, $request->all()));
    }

    public function submit(Request $request, AssistanceRequest $assistanceRequest): array
    {
        return $this->present($request, $this->requests->submit($request->user(), $assistanceRequest));
    }

    public function withdraw(Request $request, AssistanceRequest $assistanceRequest): array
    {
        return $this->present($request, $this->requests->withdraw($request->user(), $assistanceRequest));
    }

    public function approve(Request $request, AssistanceRequest $assistanceRequest): array
    {
        return $this->decide($request, $assistanceRequest, ApprovalDecision::Approve);
    }

    public function reject(Request $request, AssistanceRequest $assistanceRequest): array
    {
        return $this->decide($request, $assistanceRequest, ApprovalDecision::Reject);
    }

    public function return(Request $request, AssistanceRequest $assistanceRequest): array
    {
        return $this->decide($request, $assistanceRequest, ApprovalDecision::Return);
    }

    public function close(Request $request, AssistanceRequest $assistanceRequest, AllocationService $allocations): array
    {
        return $this->present($request, $allocations->close($request->user(), $assistanceRequest, $request->all()));
    }

    private function decide(Request $request, AssistanceRequest $assistanceRequest, ApprovalDecision $decision): array
    {
        return $this->present($request, $this->approvals->decide($request->user(), $assistanceRequest, $decision, $request->all()));
    }

    private function present(Request $http, AssistanceRequest $request): array
    {
        $sensitive = Gate::forUser($http->user())->allows('assistance_requests.view_sensitive', $request);
        $approved = $request->approvedItems()->get();
        $order = $request->revisions()->pluck('revision_number', 'id');

        return [
            ...$request->toArray(),
            'revisions' => $request->revisions()->with('items')->get()->map(fn (AssistanceRequestRevision $revision) => [
                ...$revision->only('id', 'revision_number', 'eligibility_decision_id', 'submitted_at', 'submitted_by_user_id'),
                ...($sensitive ? $revision->only('reason', 'notes') : []),
                'items' => $revision->items->map(fn (AssistanceRequestItem $item) => $item
                    ->only('id', 'line_number', 'kind', 'description', 'quantity', 'unit', 'estimated_unit_value'))->all(),
            ])->all(),
            'approvals' => $request->approvals()->with('currentStep', 'actions.step', 'actions.items')->get()
                ->sortBy(fn (ApprovalRequest $approval) => $order[$approval->revision_id])->values()
                ->map(fn (ApprovalRequest $approval) => $this->presentApproval($approval, $sensitive))->all(),
            'approved_items' => $approved->map(fn (ApprovedItem $item) => $item
                ->only('id', 'request_item_id', 'requested_quantity', 'approved_quantity', 'allocated_quantity'))->all(),
            'closures' => $request->closures()->get()->map(fn (RequestClosure $closure) => [
                ...$closure->only('closed_by_user_id', 'created_at'), ...($sensitive ? $closure->only('reason') : []),
            ])->all(),
            'delivery_progress' => $approved->isEmpty() ? null : $this->progress($request),
            'other_open_requests' => $this->otherOpenRequests($http, $request),
        ];
    }

    private function presentApproval(ApprovalRequest $approval, bool $sensitive): array
    {
        return [
            ...$approval->only('id', 'revision_id', 'workflow_version_id', 'status', 'finished_at'),
            'current_step' => $approval->currentStep?->only('id', 'step_order', 'name', 'role_id'),
            'actions' => $approval->actions->sortBy('step.step_order')->values()->map(fn (ApprovalAction $action) => [
                ...$action->only('step_id', 'actor_user_id', 'action', 'created_at'),
                'step_name' => $action->step->name,
                'lowered_items' => $action->items->map->only('request_item_id', 'previous_quantity', 'quantity')->all(),
                ...($sensitive ? $action->only('comment') : []),
            ])->all(),
        ];
    }

    private function progress(AssistanceRequest $request): string
    {
        return match (true) {
            $request->status === RequestStatus::Completed => 'full',
            Allocation::where('assistance_request_id', $request->id)->where('delivered_quantity', '>', 0)->exists() => 'partial',
            default => 'none',
        };
    }

    /**
     * IDs of unfinished requests of the same type for the person's family or, for a family, its
     * members, so that staff notice when the same need is asked for twice.
     */
    private function otherOpenRequests(Request $http, AssistanceRequest $request): array
    {
        $members = FamilyMember::whereNull('ended_at');
        $familyId = $request->family_id ?? (clone $members)->where('beneficiary_id', $request->beneficiary_id)->value('family_id');

        if ($familyId === null) {
            return [];
        }

        return AssistanceRequest::whereKeyNot($request->id)->where('assistance_type_id', $request->assistance_type_id)
            ->whereIn('status', [RequestStatus::Draft, RequestStatus::InReview, RequestStatus::Returned, RequestStatus::Approved])
            ->where(fn ($q) => $q->where('family_id', $familyId)
                ->orWhereIn('beneficiary_id', $members->where('family_id', $familyId)->select('beneficiary_id')))
            ->reachableBy($http->user())->orderBy('id')->pluck('id')->all();
    }
}
