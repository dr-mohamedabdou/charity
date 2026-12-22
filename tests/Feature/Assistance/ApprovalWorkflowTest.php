<?php

namespace Tests\Feature\Assistance;

use App\Domain\Approvals\Services\ApprovalWorkflowService;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Services\RoleService;
use Illuminate\Support\Facades\DB;

class ApprovalWorkflowTest extends AssistanceTestCase
{
    public function test_a_published_version_is_kept_and_changes_go_into_a_new_one(): void
    {
        $draft = $this->inA(ApprovalWorkflowService::class, 'saveDraft', ['steps' => $this->steps(['Only' => $this->director])], $this->workflow);
        $this->assertSame([2, 1], $draft->versions->pluck('version')->all());
        $this->assertNull($draft->versions[0]->published_at);
        $this->assertSame(['Check', 'Approval'], $draft->versions[1]->steps->pluck('name')->all());

        // Saving again replaces the draft.
        $draft = $this->inA(ApprovalWorkflowService::class, 'saveDraft', ['steps' => $this->steps(['Changed' => $this->checker])], $this->workflow);
        $this->assertSame([2, 1], $draft->versions->pluck('version')->all());
        $this->assertSame(['Changed'], $draft->versions[0]->steps->pluck('name')->all());
    }

    public function test_running_requests_keep_their_version(): void
    {
        $running = $this->submit($this->draft());
        $this->inA(ApprovalWorkflowService::class, 'saveDraft', ['steps' => $this->steps(['Only' => $this->director])], $this->workflow);

        // A draft has no effect yet.
        $person = ['beneficiary_id' => $this->person->id];
        $this->decide($this->food, 'eligible', $person);
        $this->assertSame($this->currentStep($running), $this->currentStep($second = $this->submit($this->draft($person))));
        $this->decideStep($this->checker, $second, 'return');

        $this->act(ApprovalWorkflowService::class, 'publish', $this->admin, $this->workflow);
        $this->decideStep($this->checker, $running);
        $this->assertSame('in_review', $this->statusOf($running));

        // Submitted again, the other request follows the new version.
        $this->submit($second);
        $this->decideStep($this->director, $second);
        $this->assertSame('approved', $this->statusOf($second));
    }

    public function test_a_types_own_workflow_goes_before_the_default(): void
    {
        $own = $this->publishedWorkflow('Food', ['Only' => $this->director], $this->food);
        $request = $this->submit($this->draft());
        $this->assertSame($own->versions[0]->steps[0]->id, $this->currentStep($request));

        $this->inA(ApprovalWorkflowService::class, 'update', ['is_active' => false], $own);
        $this->decide($this->food, 'eligible', ['beneficiary_id' => $this->person->id]);
        $request = $this->submit($this->draft(['beneficiary_id' => $this->person->id]));
        $this->assertSame($this->workflow->versions[0]->steps[0]->id, $this->currentStep($request));
    }

    public function test_nothing_is_approved_without_a_published_workflow(): void
    {
        // An unpublished workflow of its own does not fall back to the default.
        $own = $this->inA(ApprovalWorkflowService::class, 'create', ['name' => 'Food', 'assistance_type_id' => $this->food->id]);
        $request = $this->draft();
        $this->assertInvalid('workflow', fn () => $this->submit($request));

        $this->inA(ApprovalWorkflowService::class, 'update', ['is_active' => false], $own);
        $this->inA(ApprovalWorkflowService::class, 'update', ['is_active' => false], $this->workflow);
        $this->assertInvalid('workflow', fn () => $this->submit($request));
        $this->assertSame('draft', $this->statusOf($request));
    }

    public function test_only_one_workflow_is_active_for_each_type_and_by_default(): void
    {
        $this->assertInvalid('assistance_type_id', fn () => $this->inA(ApprovalWorkflowService::class, 'create', ['name' => 'Second default']));
        $first = $this->publishedWorkflow('Food', ['Only' => $this->director], $this->food);
        $this->assertInvalid('assistance_type_id', fn () => $this->publishedWorkflow('Food 2', ['Only' => $this->director], $this->food));

        $this->inA(ApprovalWorkflowService::class, 'update', ['is_active' => false], $first);
        $this->publishedWorkflow('Food 2', ['Only' => $this->director], $this->food);
        $this->assertInvalid('assistance_type_id', fn () => $this->inA(ApprovalWorkflowService::class, 'update', ['is_active' => true], $first));
    }

    public function test_every_step_needs_a_role_that_can_approve(): void
    {
        $workflow = $this->inA(ApprovalWorkflowService::class, 'create', ['name' => 'Food', 'assistance_type_id' => $this->food->id]);
        $publish = fn () => $this->act(ApprovalWorkflowService::class, 'publish', $this->admin, $workflow);
        $this->assertInvalid('steps', $publish);

        $this->inA(ApprovalWorkflowService::class, 'saveDraft', ['steps' => $this->steps(['Officer' => $this->officer, 'Director' => $this->director])], $workflow);
        $this->assertInvalid('steps', $publish);

        $this->inA(ApprovalWorkflowService::class, 'saveDraft', ['steps' => $this->steps(['Director' => $this->director, 'Again' => $this->director])], $workflow);
        $role = $this->roleOf($this->director);
        $setActive = fn (bool $active) => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('roles')->where('id', $role)->update(['is_active' => $active]));
        $setActive(false);
        $this->assertInvalid('steps', $publish);
        $setActive(true);
        $publish();
        $this->assertInvalid('version', $publish);

        $this->assertInvalid('steps.0.role_id', fn () => $this->inA(ApprovalWorkflowService::class, 'saveDraft', ['steps' => [['name' => 'x', 'role_id' => $this->food->id]]], $workflow));
        $this->assertInvalid('assistance_type_id', fn () => $this->inA(ApprovalWorkflowService::class, 'create', ['name' => 'x', 'assistance_type_id' => $workflow->id]));
    }

    public function test_a_role_in_a_workflow_cannot_be_deleted(): void
    {
        $role = $this->asTenant($this->tenantA, fn () => Role::findOrFail($this->roleOf($this->checker)));
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('user_roles')->where('role_id', $role->id)->delete());

        $this->assertInvalid('role', fn () => $this->act(RoleService::class, 'delete', $this->admin, $role));
        $this->assertNotNull($this->fresh($role));
    }

    public function test_workflows_need_organization_wide_access(): void
    {
        $local = $this->createUser($this->tenantA, 'local@a.test', ['approval_workflows.manage'], ['A1']);
        $wide = $this->createUser($this->tenantA, 'wide@a.test', ['approval_workflows.manage'], [], ['organization_wide_access' => true]);

        foreach ([['create', ['name' => 'x', 'assistance_type_id' => $this->food->id]], ['update', ['name' => 'x']], ['saveDraft', ['steps' => []]]] as [$method, $data]) {
            $arguments = $method === 'create' ? [$data] : [$this->workflow, $data];
            $this->assertForbidden(fn () => $this->act(ApprovalWorkflowService::class, $method, $local, ...$arguments));
            $this->act(ApprovalWorkflowService::class, $method, $wide, ...$arguments);
        }

        $this->assertForbidden(fn () => $this->act(ApprovalWorkflowService::class, 'publish', $local, $this->workflow));
    }
}
