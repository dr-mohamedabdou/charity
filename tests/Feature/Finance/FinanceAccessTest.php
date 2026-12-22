<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\CategoryService;
use App\Domain\Identity\PermissionCatalogue;
use Illuminate\Support\Str;

/** Permissions, branches and assignments through the real routes. */
class FinanceAccessTest extends FinanceTestCase
{
    public function test_every_route_needs_its_permission(): void
    {
        $routes = $this->routes();
        $registered = collect(app('router')->getRoutes())->filter(fn ($route) => Str::startsWith($route->uri(), 'financial-'));
        $this->assertCount($registered->count(), $routes, 'A route is missing from this test.');

        foreach ($routes as $i => [$permissions, $method, $path, $data]) {
            $others = array_values(array_diff(array_keys(PermissionCatalogue::PERMISSIONS), $permissions));
            $outsider = $this->createUser($this->tenantA, "outsider{$i}@a.test", $others, [], ['organization_wide_access' => true]);
            $this->assertSame(403, $this->send($outsider, $method, $path, $data)->status(), "{$method} {$path}");
        }

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        foreach ($routes as [, $method, $path]) {
            $this->json($method, 'http://charity-a.charity.test'.$path)->assertUnauthorized();
        }
    }

    public function test_accounts_of_other_branches_are_closed(): void
    {
        $user = $this->createUser($this->tenantA, 'user@a.test', $this->permissions(), ['A2']);

        foreach ($this->routes() as [, $method, $path, $data]) {
            $response = $this->send($user, $method, $path, $data);
            match (true) {
                in_array([$method, $path], [['GET', '/financial-accounts'], ['GET', '/financial-transactions']], true) => $response->assertOk()->assertJsonPath('total', 0),
                [$method, $path] === ['GET', '/financial-categories'] => $response->assertOk(),
                default => $this->assertSame(403, $response->status(), "{$method} {$path}"),
            };
        }

        // An account of the whole organization needs access to all of it.
        $local = $this->createUser($this->tenantA, 'local@a.test', $this->permissions(), ['A1', 'A2']);
        $this->send($local, 'POST', '/financial-accounts', ['code' => 'ORG', 'name' => 'x', 'type' => 'cashbox', 'branch_id' => null])->assertForbidden();
        $this->send($local, 'GET', '/financial-accounts/'.$this->account('ORG', ['branch_id' => null])->id)->assertForbidden();
    }

    public function test_another_tenants_records_do_not_exist(): void
    {
        $routes = $this->routes();
        $administrator = $this->createAdministrator($this->tenantB, 'admin@b.test');
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        foreach ($routes as [, $method, $path, $data]) {
            $response = $this->actingAs($administrator)->json($method, 'http://charity-b.charity.test'.$path, $data);
            if (preg_match('/[0-9a-f-]{36}/', $path)) {
                $this->assertSame(404, $response->status(), "{$method} {$path}");
            } elseif ($method === 'GET') {
                $this->assertSame([], $response->assertOk()->json('data') ?? $response->json());
            }
        }

        $this->json('POST', 'http://charity-b.charity.test/financial-accounts', ['code' => 'x', 'name' => 'x', 'type' => 'cashbox', 'branch_id' => $this->branches['A1']])->assertForbidden();
    }

    public function test_branch_access_alone_does_not_open_an_account(): void
    {
        $mine = $this->account('MINE');
        $other = $this->account('OTHER');
        $transaction = $this->postDraft($this->opening($mine));
        $draft = $this->opening($other);
        $cashier = $this->createUser($this->tenantA, 'cashier@a.test', [
            'financial_accounts.view', 'financial_accounts.view_balances', 'financial_transactions.view', 'financial_transactions.post',
        ], ['A1']);
        $sees = fn () => array_column($this->send($cashier, 'GET', '/financial-accounts')->assertOk()->json('data'), 'code');

        // Somebody else's assignment does not help.
        $this->assignTo($mine, $this->poster);
        $this->assertSame([], $sees());
        $this->send($cashier, 'GET', "/financial-transactions/{$transaction->id}")->assertForbidden();

        $assignment = $this->assignTo($mine, $cashier);
        $this->assertSame(['MINE'], $sees());
        $this->send($cashier, 'GET', "/financial-accounts/{$mine->id}")->assertOk()->assertJson(['balance' => '100.00', 'drafts' => 0]);
        $this->send($cashier, 'GET', "/financial-accounts/{$other->id}")->assertForbidden();
        $this->send($cashier, 'GET', '/financial-transactions')->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $transaction->id);
        $this->send($cashier, 'GET', "/financial-transactions?account_id={$other->id}")->assertJsonPath('total', 0);
        $this->send($cashier, 'POST', "/financial-transactions/{$draft->id}/post", ['version' => 1])->assertForbidden();
        $this->send($cashier, 'POST', "/financial-transactions/{$draft->id}/cancel")->assertForbidden();

        $this->act(AccountService::class, 'endAssignment', $this->admin, $assignment);
        $this->assertSame([], $sees());
        // The poster oversees the branch without any assignment.
        $this->send($this->poster, 'GET', '/financial-accounts')->assertJsonPath('total', 2);
        $this->send($this->poster, 'POST', "/financial-transactions/{$draft->id}/post", ['version' => 1])->assertOk();
    }

    public function test_managing_accounts_does_not_show_what_they_hold(): void
    {
        $account = $this->account('BANK', ['type' => 'bank', 'account_number' => '1234567890']);
        $this->postDraft($this->opening($account, 4321));
        $manager = $this->createUser($this->tenantA, 'manager@a.test', ['financial_accounts.manage', 'financial_accounts.view', 'financial_accounts.view_balances', 'financial_transactions.view'], ['A1']);
        $viewer = $this->createUser($this->tenantA, 'viewer@a.test', ['financial_accounts.view', 'financial_accounts.oversee'], ['A1']);

        $this->send($manager, 'GET', "/financial-accounts/{$account->id}")->assertOk()->assertJsonPath('account_number', '1234567890')->assertJsonMissingPath('balance');
        $this->send($manager, 'GET', '/financial-accounts')->assertJsonPath('total', 1)->assertJsonMissingPath('data.0.balance');
        $this->send($manager, 'GET', '/financial-transactions')->assertJsonPath('total', 0);
        $this->send($viewer, 'GET', "/financial-accounts/{$account->id}")->assertOk()->assertJsonPath('account_number', '…7890')->assertJsonMissingPath('balance');

        // Nor does work with families or assistance open any of it.
        $worker = $this->createUser($this->tenantA, 'worker@a.test', array_values(array_filter(array_keys(PermissionCatalogue::PERMISSIONS), fn ($code) => ! Str::startsWith($code, 'financial_'))), ['A1']);
        foreach (['/financial-accounts', "/financial-accounts/{$account->id}", '/financial-transactions', '/financial-categories'] as $path) {
            $this->send($worker, 'GET', $path)->assertForbidden();
        }

        $log = json_encode($this->securityLog->getRecords());
        foreach (['4321', '1234567890', 'Account BANK'] as $detail) {
            $this->assertStringNotContainsString($detail, $log);
        }
        foreach (['financial_account.created', 'financial_transaction.recorded', 'financial_transaction.posted'] as $event) {
            $this->assertContains($event, $this->loggedEvents());
        }
    }

    public function test_an_account_can_be_set_up_through_the_routes(): void
    {
        $account = $this->send($this->admin, 'POST', '/financial-accounts', ['code' => 'BOX', 'name' => 'Box', 'type' => 'cashbox', 'branch_id' => $this->branches['A1'], 'currency' => 'USD', 'is_active' => false])
            ->assertCreated()->assertJson(['currency' => 'EGP', 'is_active' => true, 'balance' => '0.00'])->json('id');
        $draft = $this->send($this->admin, 'POST', "/financial-accounts/{$account}/opening-balance", ['amount' => '10.5', 'transaction_date' => '2026-06-01', 'client_reference' => (string) Str::uuid(), 'status' => 'posted'])
            ->assertCreated()->assertJson(['status' => 'draft', 'amount' => '10.50', 'version' => 1])->json('id');
        $this->send($this->admin, 'GET', "/financial-accounts/{$account}")->assertJson(['balance' => '0.00', 'drafts' => 1]);
        $this->send($this->poster, 'POST', "/financial-transactions/{$draft}/post", ['version' => 1])->assertOk()->assertJson(['status' => 'posted', 'transaction_number' => 1]);
        $this->send($this->poster, 'GET', "/financial-accounts/{$account}")->assertJson(['balance' => '10.50', 'drafts' => 0]);
        $this->send($this->poster, 'GET', '/financial-transactions?status=posted&type=opening_balance&from=2026-06-01&to=2026-06-01')->assertJsonPath('total', 1);
        $this->send($this->poster, 'GET', '/financial-transactions?from=2026-06-02')->assertJsonPath('total', 0);
        $this->send($this->poster, 'GET', '/financial-transactions?to=2026-05-31')->assertJsonPath('total', 0);
        $this->send($this->poster, 'GET', '/financial-transactions?status=draft')->assertJsonPath('total', 0);
        $this->send($this->poster, 'GET', '/financial-transactions?status=x')->assertUnprocessable();
    }

    /** @return list<string> */
    private function permissions(): array
    {
        return array_values(array_filter(array_keys(PermissionCatalogue::PERMISSIONS), fn ($code) => Str::startsWith($code, 'financial_')));
    }

    /** @return list<array{list<string>, string, string, array}> Every route with the permissions that open it, and valid input. */
    private function routes(): array
    {
        $box = $this->account('ROUTES');
        $account = "/financial-accounts/{$box->id}";
        $assignment = $this->assignTo($box, $this->poster);
        $transaction = "/financial-transactions/{$this->opening($box)->id}";
        $category = $this->act(CategoryService::class, 'create', $this->admin, ['code' => 'R', 'name' => 'x', 'direction' => 'income']);
        $manage = ['financial_accounts.manage'];
        $view = ['financial_transactions.view'];
        $post = ['financial_transactions.post'];
        $opening = ['amount' => 1, 'transaction_date' => '2026-06-01', 'client_reference' => (string) Str::uuid()];

        return [
            [['financial_accounts.view'], 'GET', '/financial-accounts', []],
            [$manage, 'POST', '/financial-accounts', ['code' => 'x', 'name' => 'x', 'type' => 'cashbox', 'branch_id' => $this->branches['A1']]],
            [['financial_accounts.view'], 'GET', $account, []],
            [$manage, 'PATCH', $account, ['name' => 'x']],
            [$manage, 'POST', "{$account}/deactivate", ['reason' => 'x']],
            [$manage, 'POST', "{$account}/reactivate", ['reason' => 'x']],
            [$manage, 'GET', "{$account}/events", []],
            [$manage, 'GET', "{$account}/assignments", []],
            [$manage, 'POST', "{$account}/assignments", ['user_id' => $this->admin->id]],
            [$manage, 'POST', "{$account}/opening-balance", $opening],
            [$manage, 'POST', "/financial-account-assignments/{$assignment->id}/end", []],
            [[...$view, 'financial_categories.manage'], 'GET', '/financial-categories', []],
            [['financial_categories.manage'], 'POST', '/financial-categories', ['code' => 'x', 'name' => 'x', 'direction' => 'income']],
            [['financial_categories.manage'], 'PATCH', "/financial-categories/{$category->id}", ['name' => 'x']],
            [$view, 'GET', '/financial-transactions', []],
            [$view, 'GET', $transaction, []],
            [$manage, 'PATCH', $transaction, $opening],
            [$post, 'POST', "{$transaction}/post", ['version' => 1]],
            [$post, 'POST', "{$transaction}/cancel", []],
        ];
    }
}
