<?php

namespace App\Domain\Approvals\Services;

use App\Domain\Approvals\Models\ApprovalWorkflow;
use App\Domain\Approvals\Models\ApprovalWorkflowStep;
use App\Domain\Approvals\Models\ApprovalWorkflowVersion;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\SocialAssessment\Models\AssistanceType;
use App\Domain\SocialAssessment\Services\ChecksInput;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/** Workflows belong to the whole organization, so changing one needs organization-wide access. */
class ApprovalWorkflowService
{
    use ChecksInput;

    public const APPROVE = 'assistance_requests.approve';

    private const MANAGE = 'approval_workflows.manage';

    public function __construct(private readonly TenantContext $context, private readonly SecurityLog $log) {}

    /** Creates a workflow with a first draft. It has no effect until a version is published. */
    public function create(User $actor, array $attributes): ApprovalWorkflow
    {
        return $this->change($actor, null, function (ApprovalWorkflow $workflow) use ($actor, $attributes) {
            $data = Validator::make($attributes, [
                'name' => ['required', 'string', 'max:255'],
                'assistance_type_id' => ['nullable', 'uuid'],
                ...$this->stepRules('nullable'),
            ])->validate();
            $typeId = $data['assistance_type_id'] ?? null;
            $this->ensure($typeId === null || AssistanceType::whereKey($typeId)->exists(), 'assistance_type_id', 'Choose a type of support.');

            $workflow->forceFill(['name' => $data['name'], 'assistance_type_id' => $typeId])->save();
            $this->writeDraft($workflow, $data['steps'] ?? []);
            $this->record('created', $actor, $workflow);
        });
    }

    /** Requests under review keep their workflow, whatever happens here. */
    public function update(User $actor, ApprovalWorkflow $workflow, array $attributes): ApprovalWorkflow
    {
        return $this->change($actor, $workflow, function (ApprovalWorkflow $workflow) use ($actor, $attributes) {
            $workflow->forceFill(Validator::make($attributes, [
                'name' => ['sometimes', 'required', 'string', 'max:255'],
                'is_active' => ['sometimes', 'required', 'boolean'],
            ])->validate())->save();

            if (($fields = array_values(array_diff(array_keys($workflow->getChanges()), ['updated_at']))) !== []) {
                $this->record('updated', $actor, $workflow, ['fields' => $fields]);
            }
        });
    }

    /** Replaces the steps of the draft, starting a new draft if the last version is published. */
    public function saveDraft(User $actor, ApprovalWorkflow $workflow, array $attributes): ApprovalWorkflow
    {
        return $this->change($actor, $workflow, function (ApprovalWorkflow $workflow) use ($actor, $attributes) {
            $draft = $this->writeDraft($workflow, Validator::make($attributes, $this->stepRules('present'))->validate()['steps']);
            $this->record('draft_saved', $actor, $workflow, ['version' => $draft->version]);
        });
    }

    /** From now on, new submissions use this version. */
    public function publish(User $actor, ApprovalWorkflow $workflow): ApprovalWorkflow
    {
        return $this->change($actor, $workflow, function (ApprovalWorkflow $workflow) use ($actor) {
            $draft = $workflow->versions()->whereNull('published_at')->first();
            $this->ensure($draft !== null, 'version', 'There is no draft to publish.');

            $roleIds = $draft->steps()->pluck('role_id');
            $this->ensure($roleIds->isNotEmpty(), 'steps', 'Add at least one step.');
            $this->ensure(self::approverRoles()->whereKey($roleIds)->count() === $roleIds->unique()->count(), 'steps',
                'Every step needs an active role that has the permission to approve requests.');

            $draft->forceFill(['published_at' => now(), 'published_by_user_id' => $actor->id])->save();
            $this->record('published', $actor, $workflow, ['version' => $draft->version]);
        });
    }

    /** Roles that can be given a step. */
    public static function approverRoles(): Builder
    {
        return Role::where('is_active', true)->whereHas('permissions', fn (Builder $q) => $q->where('code', self::APPROVE));
    }

    /** @param callable(ApprovalWorkflow): void $callback Receives the locked workflow, or a new one */
    private function change(User $actor, ?ApprovalWorkflow $workflow, callable $callback): ApprovalWorkflow
    {
        $workflow ??= (new ApprovalWorkflow)->forceFill(['tenant_id' => $this->context->id()]);
        Gate::forUser($actor)->authorize(self::MANAGE, $workflow);

        return $this->transaction(function () use ($workflow, $callback) {
            if ($workflow->exists) {
                $workflow = ApprovalWorkflow::whereKey($workflow->id)->lockForUpdate()->firstOrFail();
            }

            $callback($workflow);

            return $workflow->refresh()->load('versions.steps');
        }, 'assistance_type_id', 'There is already an active workflow for this. Deactivate it first.');
    }

    private function writeDraft(ApprovalWorkflow $workflow, array $steps): ApprovalWorkflowVersion
    {
        $latest = $workflow->versions()->first();
        $draft = $latest;

        if ($latest === null || $latest->published_at !== null) {
            $draft = new ApprovalWorkflowVersion;
            $draft->forceFill(['approval_workflow_id' => $workflow->id, 'version' => ($latest->version ?? 0) + 1])->save();
        }

        ApprovalWorkflowStep::where('workflow_version_id', $draft->id)->delete();

        foreach (array_values($steps) as $i => $step) {
            $this->ensure(Role::whereKey($step['role_id'])->exists(), "steps.{$i}.role_id", 'Choose a role.');
            (new ApprovalWorkflowStep)->forceFill([
                'workflow_version_id' => $draft->id, 'step_order' => $i + 1, 'name' => $step['name'], 'role_id' => $step['role_id'],
            ])->save();
        }

        return $draft;
    }

    private function stepRules(string $presence): array
    {
        return [
            'steps' => [$presence, 'array', 'list', 'max:10'],
            'steps.*.name' => ['required', 'string', 'max:255'],
            'steps.*.role_id' => ['required', 'uuid'],
        ];
    }

    private function record(string $event, User $actor, ApprovalWorkflow $workflow, array $details = []): void
    {
        $this->log->changed("approval_workflow.{$event}", [
            'actor_id' => $actor->id, 'entity_type' => 'approval_workflow', 'entity_id' => $workflow->id, ...$details,
        ]);
    }
}
