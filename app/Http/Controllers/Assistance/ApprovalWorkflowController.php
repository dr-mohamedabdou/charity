<?php

namespace App\Http\Controllers\Assistance;

use App\Domain\Approvals\Models\ApprovalWorkflow;
use App\Domain\Approvals\Services\ApprovalWorkflowService;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The routes need approval_workflows.manage; the service also asks for organization-wide access. */
class ApprovalWorkflowController extends Controller
{
    public function __construct(private readonly ApprovalWorkflowService $workflows) {}

    public function index(): Collection
    {
        return ApprovalWorkflow::with('versions.steps')->orderBy('name')->orderBy('id')->get();
    }

    /** What a workflow editor needs to know about roles, and no more. */
    public function roles(): Collection
    {
        return ApprovalWorkflowService::approverRoles()->orderBy('name')->get(['id', 'code', 'name']);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->workflows->create($request->user(), $request->all()), 201);
    }

    public function update(Request $request, ApprovalWorkflow $workflow): ApprovalWorkflow
    {
        return $this->workflows->update($request->user(), $workflow, $request->all());
    }

    public function saveDraft(Request $request, ApprovalWorkflow $workflow): ApprovalWorkflow
    {
        return $this->workflows->saveDraft($request->user(), $workflow, $request->all());
    }

    public function publish(Request $request, ApprovalWorkflow $workflow): ApprovalWorkflow
    {
        return $this->workflows->publish($request->user(), $workflow);
    }
}
