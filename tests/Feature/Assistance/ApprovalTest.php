<?php

namespace Tests\Feature\Assistance;

use App\Domain\Assistance\Models\ApprovedItem;
use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Assistance\Services\ApprovalService;
use App\Domain\Assistance\Services\AssistanceRequestService;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;

class ApprovalTest extends AssistanceTestCase
{
    public function test_steps_are_decided_in_order_by_their_roles(): void
    {
        $request = $this->submit($this->draft());
        $this->assertSame([[$request->id], [], []], [$this->pending($this->checker), $this->pending($this->director), $this->pending($this->officer)]);
        $this->assertForbidden(fn () => $this->decideStep($this->director, $request));
        $this->assertForbidden(fn () => $this->decideStep($this->admin, $request), 'Permission alone is not enough.');

        $first = $this->currentStep($request);
        $this->decideStep($this->checker, $request);
        $this->assertSame('in_review', $this->statusOf($request));
        $this->assertSame([[], [$request->id]], [$this->pending($this->checker), $this->pending($this->director)]);
        // Meant for a step that has passed.
        $this->assertInvalid('step_id', fn () => $this->decideStep($this->director, $request, attributes: ['step_id' => $first]));

        $this->decideStep($this->director, $request);
        $this->assertSame('approved', $this->statusOf($request));
        $this->assertSame([], $this->pending($this->director));
        $this->assertSame([['1000.00', '1000.00', '0.00'], ['10.00', '10.00', '0.00']], $this->quantities($request));
    }

    public function test_the_role_must_be_active_and_the_branch_reachable(): void
    {
        $request = $this->submit($this->draft());
        $elsewhere = $this->createUser($this->tenantA, 'elsewhere@a.test', [], ['A2']);
        $this->shareRole($elsewhere, $this->checker);
        $this->assertForbidden(fn () => $this->decideStep($elsewhere, $request));

        // The permission still comes from another role, but the step's role is off.
        $this->asTenant($this->tenantA, fn () => $this->attachRole($this->checker, $this->createRole('extra', ['assistance_requests.approve'])));
        $role = $this->roleOf($this->checker);
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('roles')->where('id', $role)->update(['is_active' => false]));
        $this->assertForbidden(fn () => $this->decideStep($this->checker, $request));
        $this->assertSame([], $this->pending($this->checker));
    }

    public function test_nobody_decides_on_their_own_submission_or_twice(): void
    {
        $this->shareRole($this->officer, $this->checker);
        $this->shareRole($this->checker, $this->director);

        $request = $this->submit($this->draft());
        $this->assertSame([], $this->pending($this->officer));
        $this->assertForbidden(fn () => $this->decideStep($this->officer, $request));

        $this->decideStep($this->checker, $request);
        $this->assertSame([], $this->pending($this->checker));
        $this->assertForbidden(fn () => $this->decideStep($this->checker, $request));
        $this->assertSame('in_review', $this->statusOf($request));
    }

    public function test_nobody_decides_on_what_they_wrote_edited_or_once_submitted(): void
    {
        $write = $this->asTenant($this->tenantA, fn () => $this->createRole('writes', ['assistance_requests.create', 'assistance_requests.submit']));
        [$author, $editor, $submitter, $other] = array_map(function (string $name) use ($write) {
            $user = $this->createUser($this->tenantA, "{$name}@a.test", ['assistance_requests.view'], ['A1']);
            $this->shareRole($user, $this->checker);
            $this->asTenant($this->tenantA, fn () => $this->attachRole($user, $write));

            return $user;
        }, ['author', 'editor', 'once-submitted', 'other']);

        $request = $this->submit($this->draft(actor: $author), $submitter);
        $edit = fn ($actor) => $this->act(AssistanceRequestService::class, 'update', $actor, $request, ['notes' => 'Invented']);
        $this->assertCannotDecide($author, $request);
        $this->assertCannotDecide($submitter, $request);
        $this->decideStep($editor, $request, 'return');

        // Having edited it, the person who returned it cannot decide any more, nor can those from before.
        $edit($editor);
        $edit($editor);
        $this->submit($request);
        foreach ([$author, $editor, $submitter, $this->officer] as $user) {
            $this->assertCannotDecide($user, $request);
        }

        $this->assertSame([$request->id], $this->pending($other));
        $this->decideStep($other, $request);
        $this->assertSame([$request->id], $this->pending($this->director));
    }

    public function test_every_edit_by_everyone_counts(): void
    {
        $request = $this->draft();
        $edits = [
            'notes' => ['notes' => 'Invented'],
            'reason' => ['reason' => 'Another invented reason'],
            'priority' => ['priority' => 'urgent'],
            'items' => ['items' => [['kind' => 'money', 'quantity' => 900]]],
        ];
        $editors = [];

        // Each by someone else, before the request was ever submitted.
        foreach ($edits as $name => $edit) {
            $editors[$name] = $this->createUser($this->tenantA, "{$name}@a.test", ['assistance_requests.view', 'assistance_requests.create'], ['A1']);
            $this->shareRole($editors[$name], $this->checker);
            $this->act(AssistanceRequestService::class, 'update', $editors[$name], $request, $edit);
        }

        $this->submit($request);
        foreach ($editors as $editor) {
            $this->assertCannotDecide($editor, $request);
        }
        $this->decideStep($this->checker, $request);
    }

    public function test_nor_do_they_give_the_final_approval(): void
    {
        [$author, $editor, $submitter] = array_map(function (string $name) {
            $user = $this->createUser($this->tenantA, "{$name}@a.test", ['assistance_requests.view', 'assistance_requests.create', 'assistance_requests.submit'], ['A1']);
            $this->shareRole($user, $this->director);

            return $user;
        }, ['author', 'editor', 'submitter']);

        $request = $this->draft(actor: $author);
        $this->act(AssistanceRequestService::class, 'update', $editor, $request, ['notes' => 'Invented']);
        $this->submit($request, $submitter);
        $this->decideStep($this->checker, $request);

        foreach ([$author, $editor, $submitter] as $user) {
            $this->assertCannotDecide($user, $request);
        }
        $this->decideStep($this->director, $request);
        $this->assertSame('approved', $this->statusOf($request));
    }

    /** Neither through the application nor with plain queries, whatever the decision. */
    private function assertCannotDecide(User $user, AssistanceRequest $request): void
    {
        $this->assertNotContains($request->id, $this->pending($user));
        foreach (['approve', 'reject', 'return'] as $decision) {
            $this->assertForbidden(fn () => $this->decideStep($user, $request, $decision), $decision);
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant($this->tenantA, function () use ($user, $request, $decision) {
                $round = DB::table('approval_requests')->where('assistance_request_id', $request->id)->where('status', 'in_progress')->first();
                DB::table('approval_actions')->insert([
                    'tenant_id' => $round->tenant_id, 'approval_request_id' => $round->id, 'workflow_version_id' => $round->workflow_version_id,
                    'step_id' => $round->current_step_id, 'submitted_by_user_id' => $round->submitted_by_user_id, 'actor_user_id' => $user->id,
                    'action' => $decision, 'comment' => 'Invented comment', 'created_at' => now(),
                ]);
            }));
        }
    }

    public function test_quantities_can_only_be_lowered(): void
    {
        $request = $this->submit($this->draft());
        [$money, $boxes] = $this->asTenant($this->tenantA, fn () => $request->latestRevision()->items->pluck('id')->all());
        $lower = fn ($id, $quantity) => ['items' => [['item_id' => $id, 'quantity' => $quantity]]];

        $this->assertInvalid('items.0.quantity', fn () => $this->decideStep($this->checker, $request, attributes: $lower($money, '1000.01')));
        $this->assertInvalid('items.0.item_id', fn () => $this->decideStep($this->checker, $request, attributes: $lower($request->id, 1)));
        $this->assertInvalid('items', fn () => $this->decideStep($this->checker, $request, 'reject', $lower($money, 1)));
        $this->decideStep($this->checker, $request, attributes: $lower($money, '750.50'));

        // The next approver starts from what is left.
        $this->assertInvalid('items.0.quantity', fn () => $this->decideStep($this->director, $request, attributes: $lower($money, 800)));
        $this->assertInvalid('items', fn () => $this->decideStep($this->director, $request, attributes: ['items' => [['item_id' => $money, 'quantity' => 0], ['item_id' => $boxes, 'quantity' => 0]]]));
        $this->decideStep($this->director, $request, attributes: $lower($boxes, 0));
        $this->assertSame([['1000.00', '750.50', '0.00'], ['10.00', '0.00', '0.00']], $this->quantities($request));
    }

    public function test_a_returned_request_starts_again_and_keeps_what_was_asked_before(): void
    {
        $request = $this->submit($this->draft());
        $this->decideStep($this->checker, $request);
        $this->assertInvalid('comment', fn () => $this->decideStep($this->director, $request, 'return', ['comment' => null]));
        $this->decideStep($this->director, $request, 'return');
        $this->assertSame('returned', $this->statusOf($request));

        $this->act(AssistanceRequestService::class, 'update', $this->officer, $request, ['items' => [['kind' => 'money', 'quantity' => 400]]]);
        $this->submit($request);
        $this->assertSame(1, $this->fresh($request)->request_number);
        $this->asTenant($this->tenantA, fn () => $this->assertSame([[1, 2], [2, 1], ['returned', 'in_progress']], [
            $request->revisions()->pluck('revision_number')->all(),
            $request->revisions()->withCount('items')->pluck('items_count')->all(),
            $request->revisions()->get()->map(fn ($r) => $request->approvals()->where('revision_id', $r->id)->sole()->status->value)->all(),
        ]));

        // Everyone decides again, in order.
        $this->assertForbidden(fn () => $this->decideStep($this->director, $request));
        $this->decideStep($this->checker, $request);
        $this->decideStep($this->director, $request);
        $this->assertSame([['400.00', '400.00', '0.00']], $this->quantities($request));
    }

    public function test_a_rejection_is_final(): void
    {
        $request = $this->submit($this->draft());
        $this->assertInvalid('comment', fn () => $this->decideStep($this->checker, $request, 'reject', ['comment' => '']));
        $this->decideStep($this->checker, $request, 'reject');

        $this->assertSame('rejected', $this->statusOf($request));
        $this->assertSame([], $this->quantities($request));
        $this->assertInvalid('status', fn () => $this->submit($request));
        $this->draft();
    }

    public function test_final_approval_needs_current_eligibility(): void
    {
        $request = $this->submit($this->draft());
        $this->decide($this->food, 'suspended');
        // Earlier steps can go on.
        $this->decideStep($this->checker, $request);
        $this->assertInvalid('eligibility', fn () => $this->decideStep($this->director, $request));
        $this->assertSame('in_review', $this->statusOf($request));

        $this->decide($this->food, 'eligible', ['expires_at' => '2026-06-20']);
        $this->travelTo('2026-06-25 12:00:00');
        $this->assertInvalid('eligibility', fn () => $this->decideStep($this->director, $request));
        $this->travelTo('2026-06-19 12:00:00');
        $this->decideStep($this->director, $request);
        $this->assertSame('approved', $this->statusOf($request));
    }

    private function pending($user): array
    {
        return $this->asTenant($this->tenantA, fn () => $this->app->make(ApprovalService::class)->pendingFor($user)->pluck('id')->all());
    }

    private function quantities($request): array
    {
        $ids = $this->approvedItems($request);

        return $this->asTenant($this->tenantA, fn () => array_map(fn ($id) => array_values(
            ApprovedItem::find($id)->only('requested_quantity', 'approved_quantity', 'allocated_quantity')), $ids));
    }
}
