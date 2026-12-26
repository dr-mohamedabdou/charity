<?php

namespace Tests\Feature\Assistance;

use App\Domain\Approvals\ApprovalDecision;
use App\Domain\Approvals\Models\ApprovalWorkflow;
use App\Domain\Approvals\Services\ApprovalWorkflowService;
use App\Domain\Assistance\Models\Allocation;
use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Assistance\Models\Distribution;
use App\Domain\Assistance\Services\AllocationService;
use App\Domain\Assistance\Services\ApprovalService;
use App\Domain\Assistance\Services\AssistanceRequestService;
use App\Domain\Assistance\Services\DistributionService;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\SocialAssessment\Models\AssistanceType;
use App\Domain\Tenancy\Models\Tenant;
use Closure;
use Illuminate\Support\Str;
use Tests\Feature\SocialAssessment\SocialAssessmentTestCase;

/**
 * Family F1 is eligible for food. The default workflow has two steps: a checker, then a director.
 * The officer submits requests; the administrator does the rest.
 */
abstract class AssistanceTestCase extends SocialAssessmentTestCase
{
    protected AssistanceType $food;

    protected ApprovalWorkflow $workflow;

    protected User $officer;

    protected User $checker;

    protected User $director;

    protected function setUp(): void
    {
        parent::setUp();

        $this->food = $this->supportType('food');
        $this->decide($this->food, 'eligible', ['effective_from' => '2026-01-01']);

        $this->officer = $this->createUser($this->tenantA, 'officer@a.test', ['assistance_requests.view', 'assistance_requests.create', 'assistance_requests.submit'], ['A1']);
        $this->checker = $this->createUser($this->tenantA, 'checker@a.test', ['assistance_requests.view', 'assistance_requests.approve'], ['A1']);
        $this->director = $this->createUser($this->tenantA, 'director@a.test', ['assistance_requests.view', 'assistance_requests.approve'], ['A1']);
        $this->workflow = $this->publishedWorkflow('Default', ['Check' => $this->checker, 'Approval' => $this->director]);
    }

    protected function roleOf(User $user): string
    {
        return $this->asTenant($this->tenantA, fn () => Role::where('code', 'role-'.str_replace(['@', '.'], '-', $user->email))->firstOrFail()->id);
    }

    /** @param array<string, User> $steps Step names, each with a user who has the role for it */
    protected function publishedWorkflow(string $name, array $steps, ?AssistanceType $type = null): ApprovalWorkflow
    {
        $workflow = $this->inA(ApprovalWorkflowService::class, 'create', [
            'name' => $name, 'assistance_type_id' => $type?->id, 'steps' => $this->steps($steps),
        ]);

        return $this->act(ApprovalWorkflowService::class, 'publish', $this->admin, $workflow);
    }

    protected function steps(array $steps): array
    {
        return array_map(fn (string $name, User $user) => ['name' => $name, 'role_id' => $this->roleOf($user)], array_keys($steps), $steps);
    }

    protected function act(string $service, string $method, User $actor, mixed ...$arguments): mixed
    {
        return $this->asTenant($this->tenantA, fn () => $this->app->make($service)->{$method}($actor, ...$arguments));
    }

    /** By default for family F1: 1000 in money and 10 boxes. */
    protected function draft(array $attributes = [], ?User $actor = null): AssistanceRequest
    {
        return $this->act(AssistanceRequestService::class, 'create', $actor ?? $this->officer, [
            ...(isset($attributes['beneficiary_id']) ? [] : ['family_id' => $this->family->id]),
            'assistance_type_id' => $this->food->id,
            'reason' => 'Invented reason',
            'items' => [
                ['kind' => 'money', 'quantity' => 1000],
                ['kind' => 'in_kind', 'description' => 'Food box', 'quantity' => 10, 'unit' => 'box', 'estimated_unit_value' => 250.5],
            ],
            ...$attributes,
        ]);
    }

    protected function submit(AssistanceRequest $request, ?User $actor = null): AssistanceRequest
    {
        return $this->act(AssistanceRequestService::class, 'submit', $actor ?? $this->officer, $request);
    }

    /** Decides the step that the request has reached. */
    protected function decideStep(User $actor, AssistanceRequest $request, string $decision = 'approve', array $attributes = []): AssistanceRequest
    {
        return $this->act(ApprovalService::class, 'decide', $actor, $request, ApprovalDecision::from($decision), [
            'step_id' => $this->currentStep($request), ...($decision === 'approve' ? [] : ['comment' => 'Invented comment']), ...$attributes,
        ]);
    }

    protected function currentStep(AssistanceRequest $request): ?string
    {
        return $this->asTenant($this->tenantA, fn () => $request->approvals()->where('status', 'in_progress')->value('current_step_id'));
    }

    protected function approved(array $attributes = []): AssistanceRequest
    {
        $request = $this->submit($this->draft($attributes));
        $this->decideStep($this->checker, $request);

        return $this->decideStep($this->director, $request);
    }

    /** @return list<string> IDs of the approved items, in the order of the request. */
    protected function approvedItems(AssistanceRequest $request): array
    {
        return $this->asTenant($this->tenantA, fn () => $request->approvedItems()->with('item')->get()->sortBy('item.line_number')->pluck('id')->all());
    }

    protected function allocate(AssistanceRequest $request, string|int|float $quantity, int $line = 0, array $attributes = []): Allocation
    {
        return $this->act(AllocationService::class, 'allocate', $this->admin, $request, [
            'approved_item_id' => $this->approvedItems($request)[$line], 'quantity' => $quantity, 'client_reference' => (string) Str::uuid(), ...$attributes,
        ]);
    }

    /** @param array<string, string|int|float> $quantities By allocation ID */
    protected function deliver(AssistanceRequest $request, array $quantities, array $attributes = []): Distribution
    {
        return $this->act(DistributionService::class, 'deliver', $this->admin, $request, $this->delivery($quantities, $attributes));
    }

    protected function delivery(array $quantities, array $attributes = []): array
    {
        return [
            'delivery_method' => 'other', 'acknowledgement' => 'signature', 'client_reference' => (string) Str::uuid(),
            ...(isset($attributes['recipient_beneficiary_id']) ? [] : ['recipient_name' => 'Invented Neighbour', 'recipient_relationship' => 'neighbour']),
            'items' => array_map(fn ($id, $quantity) => ['allocation_id' => $id, 'quantity' => $quantity], array_keys($quantities), $quantities),
            ...$attributes,
        ];
    }

    /** In a transaction of the first organization. The owner role meets no policy but the isolation. */
    protected function asOwner(Closure $callback): mixed
    {
        return $this->owner()->transaction(function ($owner) use ($callback) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);

            return $callback($owner);
        });
    }

    /**
     * Runs one of the transactions printed under a heading of docs/assistance.md, as the owner role.
     *
     * @return list<object> The rows of its last statement
     */
    protected function documentedSql(string $heading, int $block, Tenant $tenant, array $values = []): array
    {
        $section = Str::before(Str::after(file_get_contents(base_path('docs/assistance.md')), "\n### {$heading}\n"), "\n## ");
        preg_match_all('/```sql\nBEGIN;\n(.*?)\n(?:ROLLBACK|COMMIT);\n```/s', Str::before($section, "\n### "), $blocks);
        $this->assertCount(2, $blocks[1], $heading);
        $sql = strtr($blocks[1][$block], ['<organization ID>' => $tenant->id, ...$values]);

        return $this->owner()->transaction(function ($owner) use ($sql) {
            foreach (array_filter(array_map(trim(...), explode(';', $sql))) as $statement) {
                $rows = $owner->select($statement);
            }

            return $rows;
        });
    }

    protected function statusOf(AssistanceRequest $request): string
    {
        return $this->fresh($request)->status->value;
    }

    /** Gives a user the role that someone else has. */
    protected function shareRole(User $user, User $of): void
    {
        $role = $this->asTenant($this->tenantA, fn () => Role::findOrFail($this->roleOf($of)));
        $this->asTenant($this->tenantA, fn () => $this->attachRole($user, $role));
    }

    protected function fresh(mixed $record): mixed
    {
        return $this->asTenant($this->tenantA, fn () => $record->fresh());
    }
}
