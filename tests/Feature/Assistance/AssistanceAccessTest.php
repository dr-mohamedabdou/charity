<?php

namespace Tests\Feature\Assistance;

use App\Domain\Assistance\Services\AllocationService;
use App\Domain\Beneficiaries\Services\FamilyService;
use App\Domain\Identity\PermissionCatalogue;
use Illuminate\Support\Str;

/** Permissions, branches and privacy through the real routes. */
class AssistanceAccessTest extends AssistanceTestCase
{
    private const PREFIXES = ['approval-roles', 'approval-workflows', 'assistance-requests', 'assistance-allocations', 'assistance-distributions'];

    public function test_every_route_needs_its_permission(): void
    {
        $routes = $this->routes();
        $registered = collect(app('router')->getRoutes())->filter(fn ($route) => in_array(Str::before($route->uri(), '/'), self::PREFIXES, true));
        $this->assertCount($registered->count(), $routes, 'A route is missing from this test.');

        // Everything but the one permission, including full access to the people concerned.
        foreach ($routes as $i => [$permission, $method, $path, $data]) {
            $others = array_values(array_diff(array_keys(PermissionCatalogue::PERMISSIONS), [$permission]));
            $outsider = $this->createUser($this->tenantA, "outsider{$i}@a.test", $others, [], ['organization_wide_access' => true]);
            $this->assertSame(403, $this->send($outsider, $method, $path, $data)->status(), "{$method} {$path}");
        }

        $this->app['auth']->forgetGuards();
        $this->flushSession();

        foreach ($routes as [, $method, $path]) {
            $this->json($method, 'http://charity-a.charity.test'.$path)->assertUnauthorized();
        }
    }

    public function test_records_outside_the_users_branches_are_closed(): void
    {
        $user = $this->createUser($this->tenantA, 'user@a.test', $this->permissions(), ['A2']);

        foreach ($this->routes() as [, $method, $path, $data]) {
            $response = $this->send($user, $method, $path, $data);

            match (true) {
                in_array([$method, $path], [['GET', '/assistance-requests'], ['GET', '/assistance-requests/pending-approval']], true) => $response->assertOk()->assertJsonPath('total', 0),
                $method === 'GET' && Str::startsWith($path, '/approval-') => $response->assertOk(),
                default => $this->assertSame(403, $response->status(), "{$method} {$path}"),
            };
        }
    }

    public function test_another_tenants_records_do_not_exist(): void
    {
        $routes = $this->routes();
        $administrator = $this->createAdministrator($this->tenantB, 'admin@b.test');
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        foreach ($routes as [, $method, $path, $data]) {
            $response = $this->signedInAs($administrator)->json($method, 'http://charity-b.charity.test'.$path, $data);

            if (preg_match('/[0-9a-f-]{36}/', $path) || isset($data['family_id'])) {
                $this->assertSame(404, $response->status(), "{$method} {$path}");
            } elseif ($method === 'GET' && $path !== '/approval-roles') {
                $this->assertSame([], $response->assertOk()->json('data') ?? $response->json());
            }
        }

        // The administrator's own family and workflow with tenant A's definitions.
        $own = $this->family('F1', 'B1', $this->tenantB);
        $post = fn (string $path, array $data) => $this->signedInAs($administrator)->json('POST', 'http://charity-b.charity.test'.$path, $data);
        $post('/assistance-requests', ['family_id' => $own->id, 'assistance_type_id' => $this->food->id])->assertJsonValidationErrors('assistance_type_id');
        $post('/approval-workflows', ['name' => 'x', 'assistance_type_id' => $this->food->id])->assertJsonValidationErrors('assistance_type_id');
        $workflow = $this->signedInAs($administrator)->json('GET', 'http://charity-b.charity.test/approval-workflows')->json('0.id');
        $this->json('PUT', "http://charity-b.charity.test/approval-workflows/{$workflow}/draft", ['steps' => [['name' => 'x', 'role_id' => $this->roleOf($this->checker)]]])
            ->assertJsonValidationErrors('steps.0.role_id');
    }

    public function test_reasons_and_comments_need_their_own_permission(): void
    {
        $request = $this->submit($this->draft(['reason' => 'Secret reason', 'notes' => 'Secret notes']));
        $this->decideStep($this->checker, $request, attributes: ['comment' => 'Secret comment']);
        $this->decideStep($this->director, $request);
        $allocation = $this->allocate($request, 10, attributes: ['funding_note' => 'Secret source']);
        $this->deliver($request, [$allocation->id => 1], ['recipient_name' => 'Secret neighbour', 'notes' => 'Secret remark', 'payment_reference' => 'Secret number']);
        $this->act(AllocationService::class, 'close', $this->admin, $request, ['reason' => 'Secret end']);
        $path = "/assistance-requests/{$request->id}";

        $viewer = $this->createUser($this->tenantA, 'viewer@a.test', ['assistance_requests.view'], ['A1']);
        foreach (['/assistance-requests', $path, "{$path}/allocations"] as $url) {
            $this->assertStringNotContainsString('Secret', $this->send($viewer, 'GET', $url)->assertOk()->getContent());
        }
        $this->assertStringNotContainsString('Secret', $this->send($this->admin, 'GET', '/assistance-requests')->assertOk()->getContent());
        $this->send($viewer, 'GET', "{$path}/distributions")->assertForbidden();

        $reader = $this->createUser($this->tenantA, 'reader@a.test', ['assistance_requests.view', 'assistance_requests.view_sensitive'], ['A1']);
        $this->send($reader, 'GET', $path)->assertJson([
            'closures' => [['reason' => 'Secret end', 'closed_by_user_id' => $this->admin->id]], 'delivery_progress' => 'partial',
            'revisions' => [['reason' => 'Secret reason', 'notes' => 'Secret notes']], 'approvals' => [['actions' => [['comment' => 'Secret comment']]]],
        ]);
        $this->send($reader, 'GET', "{$path}/allocations")->assertJsonPath('0.funding_note', 'Secret source')->assertJsonPath('0.releases.0.reason', 'Secret end');
        $this->send($this->admin, 'GET', "{$path}/distributions")->assertJsonPath('0.recipient_name', 'Secret neighbour')->assertJsonPath('0.items.0.quantity', '1.00');

        // Nor does the log hold any of it, or any quantity.
        $log = $this->withoutIdsAndTimes(json_encode($this->securityLog->getRecords()));
        foreach (['Secret', '1000', 'neighbour'] as $detail) {
            $this->assertStringNotContainsString($detail, $log);
        }
        foreach (['approval_workflow.published', 'assistance_request.created', 'assistance_request.submitted', 'assistance_request.step_decided', 'assistance_request.closed',
            'assistance_allocation.created', 'assistance_allocation.released', 'assistance_distribution.recorded'] as $event) {
            $this->assertContains($event, $this->loggedEvents());
        }
    }

    public function test_a_request_shows_other_open_requests_for_the_same_need(): void
    {
        $this->assign($this->family, $this->person);
        $family = $this->draft();
        $member = $this->draft(['beneficiary_id' => $this->person->id]);
        $this->draft(['beneficiary_id' => $this->person->id, 'assistance_type_id' => $this->supportType('rent')->id]);
        $this->draft(['beneficiary_id' => $this->beneficiary('P2')->id]);

        $this->send($this->officer, 'GET', "/assistance-requests/{$family->id}")->assertJsonPath('other_open_requests', [$member->id]);
        $this->send($this->officer, 'GET', "/assistance-requests/{$member->id}")->assertJsonPath('other_open_requests', [$family->id]);
    }

    public function test_a_request_can_be_worked_through_the_routes(): void
    {
        $request = $this->send($this->officer, 'POST', '/assistance-requests', [
            'family_id' => $this->family->id, 'assistance_type_id' => $this->food->id, 'reason' => 'Invented', 'status' => 'approved',
            'items' => [['kind' => 'money', 'quantity' => 100]],
        ])->assertCreated()->assertJson(['status' => 'draft', 'branch_id' => $this->branches['A1'], 'delivery_progress' => null])->json();
        $path = "/assistance-requests/{$request['id']}";

        $step = $this->send($this->officer, 'POST', "{$path}/submit")->assertOk()->assertJson(['status' => 'in_review', 'request_number' => 1])->json('approvals.0.current_step.id');
        $this->send($this->checker, 'GET', '/assistance-requests/pending-approval')->assertJsonPath('total', 1);
        $step = $this->send($this->checker, 'POST', "{$path}/approve", ['step_id' => $step])->assertOk()->json('approvals.0.current_step.id');
        $item = $this->send($this->director, 'POST', "{$path}/approve", ['step_id' => $step])->assertOk()
            ->assertJson(['status' => 'approved', 'delivery_progress' => 'none'])->json('approved_items.0.id');

        $allocation = $this->send($this->admin, 'POST', "{$path}/allocations", ['approved_item_id' => $item, 'quantity' => 100, 'client_reference' => (string) Str::uuid()])
            ->assertCreated()->assertJson(['quantity' => '100.00', 'delivered_quantity' => '0.00'])->json('id');
        $delivery = $this->send($this->admin, 'POST', "{$path}/distributions", $this->delivery([$allocation => 100]))->assertCreated()->json('id');
        $this->send($this->officer, 'GET', $path)->assertJson(['status' => 'completed', 'delivery_progress' => 'full']);
        $this->send($this->admin, 'POST', "/assistance-distributions/{$delivery}/reverse", ['reason' => 'Invented'])->assertOk()->assertJsonPath('reversal_reason', 'Invented');
        $this->send($this->officer, 'GET', $path)->assertJson(['status' => 'approved', 'delivery_progress' => 'none']);
        $this->send($this->officer, 'GET', '/assistance-requests?status=approved')->assertJsonPath('total', 1);
        $this->send($this->officer, 'GET', '/assistance-requests?status=nonsense')->assertUnprocessable();
    }

    public function test_allocations_and_deliveries_follow_the_subject(): void
    {
        $request = $this->approved();
        $allocation = $this->allocate($request, 10);
        $delivery = $this->deliver($request, [$allocation->id => 1]);
        $local = $this->createUser($this->tenantA, 'local@a.test', $this->permissions(), ['A1']);
        $this->act(FamilyService::class, 'moveToBranch', $this->admin, $this->family, ['branch_id' => $this->branches['A2']]);

        $this->send($local, 'POST', "/assistance-allocations/{$allocation->id}/release", ['reason' => 'x'])->assertForbidden();
        $this->send($local, 'POST', "/assistance-distributions/{$delivery->id}/reverse", ['reason' => 'x'])->assertForbidden();
        $this->send($this->admin, 'GET', "/assistance-requests/{$request->id}/allocations")->assertJsonPath('0.branch_id', $this->branches['A1']);
    }

    /** @return list<string> */
    private function permissions(): array
    {
        return array_values(array_filter(array_keys(PermissionCatalogue::PERMISSIONS), fn ($code) => Str::startsWith($code, ['assistance_requests.', 'assistance_allocations.', 'assistance_distributions.', 'approval_workflows.'])));
    }

    /** @return list<array{string, string, string, array}> Every route with its permission and valid input. */
    private function routes(): array
    {
        $approved = $this->approved();
        $allocation = $this->allocate($approved, 10);
        $delivery = $this->deliver($approved, [$allocation->id => 1]);
        $draft = "/assistance-requests/{$this->draft()->id}";
        $free = $this->supportType('advice', ['requires_eligibility' => false]);
        $review = $this->submit($this->draft(['assistance_type_id' => $free->id]));
        $decision = ['step_id' => $this->currentStep($review), 'comment' => 'x'];
        $review = "/assistance-requests/{$review->id}";
        $request = "/assistance-requests/{$approved->id}";
        $workflow = "/approval-workflows/{$this->workflow->id}";
        $reason = ['reason' => 'x'];

        return [
            ['approval_workflows.manage', 'GET', '/approval-roles', []],
            ['approval_workflows.manage', 'GET', '/approval-workflows', []],
            ['approval_workflows.manage', 'POST', '/approval-workflows', ['name' => 'x']],
            ['approval_workflows.manage', 'PATCH', $workflow, ['name' => 'x']],
            ['approval_workflows.manage', 'PUT', "{$workflow}/draft", ['steps' => []]],
            ['approval_workflows.manage', 'POST', "{$workflow}/publish", []],
            ['assistance_requests.view', 'GET', '/assistance-requests', []],
            ['assistance_requests.create', 'POST', '/assistance-requests', ['family_id' => $this->family->id, 'assistance_type_id' => $free->id]],
            ['assistance_requests.approve', 'GET', '/assistance-requests/pending-approval', []],
            ['assistance_requests.view', 'GET', $request, []],
            ['assistance_requests.create', 'PATCH', $draft, []],
            ['assistance_requests.submit', 'POST', "{$draft}/submit", []],
            ['assistance_requests.submit', 'POST', "{$draft}/withdraw", []],
            ['assistance_requests.approve', 'POST', "{$review}/approve", $decision],
            ['assistance_requests.approve', 'POST', "{$review}/reject", $decision],
            ['assistance_requests.approve', 'POST', "{$review}/return", $decision],
            ['assistance_allocations.manage', 'POST', "{$request}/close", $reason],
            ['assistance_requests.view', 'GET', "{$request}/allocations", []],
            ['assistance_allocations.manage', 'POST', "{$request}/allocations", ['approved_item_id' => $this->approvedItems($approved)[0], 'quantity' => 1, 'client_reference' => (string) Str::uuid()]],
            ['assistance_allocations.manage', 'POST', "/assistance-allocations/{$allocation->id}/release", $reason],
            ['assistance_distributions.view', 'GET', "{$request}/distributions", []],
            ['assistance_distributions.record', 'POST', "{$request}/distributions", $this->delivery([$allocation->id => 1])],
            ['assistance_distributions.reverse', 'POST', "/assistance-distributions/{$delivery->id}/reverse", $reason],
        ];
    }
}
