<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\CategoryService;
use App\Domain\Identity\PermissionCatalogue;
use Illuminate\Support\Facades\DB;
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
                in_array([$method, $path], [['GET', '/financial-accounts'], ['GET', '/financial-transactions'], ['GET', '/financial-documents/missing'], ['GET', '/financial-documents/deletion-requests'], ['GET', '/financial-documents/past-period']], true) => $response->assertOk()->assertJsonPath('total', 0),
                [$method, $path] === ['GET', '/financial-categories'] => $response->assertOk(),
                $path === '/financial-reports/balances' => $response->assertOk()->assertJsonPath('accounts', []),
                Str::startsWith($path, '/financial-reports/') => $response->assertOk()->assertJsonPath('branches', []),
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
            $response = $this->signedInAs($administrator)->json($method, 'http://charity-b.charity.test'.$path, $data);
            if (preg_match('/[0-9a-f-]{36}/', $path)) {
                $this->assertSame(404, $response->status(), "{$method} {$path}");
            } elseif ($path === '/financial-documents/scanning') {
                $response->assertOk()->assertJson(['waiting' => 0, 'infected' => 0]);
            } elseif ($method === 'GET') {
                $this->assertSame([], $response->assertOk()->json('data') ?? $response->json('accounts') ?? $response->json('branches') ?? $response->json());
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

        $log = $this->withoutIdsAndTimes(json_encode($this->securityLog->getRecords()));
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

    public function test_recording_needs_access_to_every_account_involved(): void
    {
        [$mine, $other] = [$this->account('MINE'), $this->account('OTHER')];
        $cashier = $this->createUser($this->tenantA, 'cashier@a.test', $this->without('financial_accounts.oversee', 'financial_transactions.view_sensitive', 'financial_accounts.manage'), ['A1']);
        $this->assignTo($mine, $cashier);
        $income = $this->send($cashier, 'POST', '/financial-transactions', $this->entry('income', $mine, 100, ['counterparty_name' => 'Secret giver']))->assertCreated()
            ->assertJson(['status' => 'draft', 'is_reversed' => false, 'reversal' => null])->assertJsonMissingPath('counterparty_name')->json('id');
        // Received and posted at the counter by one person.
        $this->send($cashier, 'POST', "/financial-transactions/{$income}/post", ['version' => 1])->assertOk()->assertJson(['status' => 'posted']);

        $refused = [
            ['/financial-transactions', $this->entry('income', $other, 1)], ['/financial-transactions', $this->entry('expense', $other, 1)],
            ['/financial-transfers', $this->transfer($mine, $other, 1)], ['/financial-transfers', $this->transfer($other, $mine, 1)],
            ["/financial-transactions/{$income}/reverse", $this->reversal('refund', ['transaction_date' => '2026-06-12', 'account_id' => $other->id])],
        ];
        foreach ($refused as [$path, $data]) {
            $this->send($cashier, 'POST', $path, $data)->assertForbidden();
        }
        $draft = $this->send($cashier, 'POST', '/financial-transactions', $this->entry('expense', $mine, 1))->assertCreated()->json('id');
        $this->send($cashier, 'PATCH', "/financial-transactions/{$draft}", $this->entry('expense', $other, 1))->assertForbidden();
        $elsewhere = $this->draft(null, $other, 5);
        // Refused before anything is said about it.
        $this->send($cashier, 'POST', "/financial-transactions/{$elsewhere}/reverse", $this->reversal())->assertForbidden();
        $this->postDirectly($elsewhere);
        $this->send($cashier, 'POST', "/financial-transactions/{$elsewhere}/reverse", $this->reversal())->assertForbidden();

        // Names and reasons need their own permission, and the log never holds them.
        $reversal = $this->send($cashier, 'POST', "/financial-transactions/{$income}/reverse", $this->reversal(attributes: ['reason' => 'Secret reason']))
            ->assertCreated()->assertJsonMissingPath('reversal_reason')->json('id');
        foreach (['/financial-transactions', "/financial-transactions/{$income}", "/financial-transactions/{$reversal}"] as $path) {
            $this->assertStringNotContainsString('Secret', $this->send($cashier, 'GET', $path)->assertOk()->getContent());
        }
        $this->send($this->admin, 'GET', "/financial-transactions/{$income}")->assertJson(['counterparty_name' => 'Secret giver', 'reversal' => ['id' => $reversal, 'status' => 'draft']]);
        $this->send($this->admin, 'GET', "/financial-transactions/{$reversal}")->assertJson(['reversal_reason' => 'Secret reason']);
        $this->assertStringNotContainsString('Secret', json_encode($this->securityLog->getRecords()));
        $this->assertContains('financial_transaction.reversal_recorded', $this->loggedEvents());

        $this->send($cashier, 'POST', "/financial-transactions/{$reversal}/post", ['version' => 1])->assertForbidden();
        $this->send($this->poster, 'POST', "/financial-transactions/{$reversal}/post", ['version' => 1])->assertOk();
        $this->send($cashier, 'GET', "/financial-transactions/{$income}")->assertJson(['status' => 'posted', 'is_reversed' => true]);
    }

    public function test_each_type_has_its_own_permission(): void
    {
        [$box, $other] = [$this->account('BOX'), $this->account('BOX2')];
        $posted = $this->draft(null, $box, 5);
        $this->postDirectly($posted);
        foreach ([
            'financial_transactions.record_income' => ['/financial-transactions', fn () => $this->entry('income', $box, 1)],
            'financial_transactions.record_expense' => ['/financial-transactions', fn () => $this->entry('expense', $box, 1)],
            'financial_transfers.record' => ['/financial-transfers', fn () => $this->transfer($box, $other, 1)],
            'financial_transactions.reverse' => ["/financial-transactions/{$posted}/reverse", fn () => $this->reversal()],
        ] as $permission => [$path, $data]) {
            $only = $this->createUser($this->tenantA, 'only'.md5($permission).'@a.test', [$permission, 'financial_accounts.oversee'], ['A1']);
            $without = $this->createUser($this->tenantA, 'not'.md5($permission).'@a.test', $this->without($permission), ['A1']);
            $this->send($without, 'POST', $path, $data())->assertForbidden();
            $this->send($without, 'POST', $path, ['type' => $data()['type'] ?? null])->assertForbidden();
            $id = $this->send($only, 'POST', $path, $data())->assertCreated()->json('id');
            // Recording does not include posting, but one's own draft can be withdrawn.
            $this->send($only, 'POST', "/financial-transactions/{$id}/post", ['version' => 1])->assertForbidden();
            $this->send($only, 'POST', "/financial-transactions/{$id}/cancel")->assertOk()->assertJson(['status' => 'cancelled']);
        }
    }

    /** @return list<string> */
    private function without(string ...$permissions): array
    {
        return array_values(array_diff($this->permissions(), $permissions));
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
        $other = $this->account('ROUTES2');
        $income = $this->draft(null, $other, 5);
        $this->postDirectly($income);
        $document = '/financial-documents/'.$this->document(Str::afterLast($transaction, '/'));
        $manage = ['financial_accounts.manage'];
        $period = '?from=2026-06-01&to=2026-06-15';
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
            [[...$view, 'financial_categories.manage', 'financial_transactions.record_income', 'financial_transactions.record_expense'], 'GET', '/financial-categories', []],
            [['financial_categories.manage'], 'POST', '/financial-categories', ['code' => 'x', 'name' => 'x', 'direction' => 'income']],
            [['financial_categories.manage'], 'PATCH', "/financial-categories/{$category->id}", ['name' => 'x']],
            [['financial_periods.close'], 'GET', '/financial-setup', []],
            [['financial_periods.close'], 'POST', '/financial-setup', ['starts_on' => '2026-06-01']],
            [['financial_periods.close'], 'GET', '/financial-closings', []],
            [['financial_periods.close'], 'POST', '/financial-closings', ['closed_through' => '2026-01-31']],
            [['financial_periods.close'], 'POST', '/financial-closings/reopen', ['closed_through' => null, 'reason' => 'x']],
            // Whoever has only one of the two permissions for a statement is refused in ReportsTest.
            [[...$view, 'financial_accounts.view_balances'], 'GET', "{$account}/statement{$period}", []],
            [['financial_accounts.view_balances'], 'GET', '/financial-reports/balances', []],
            ...array_map(fn (string $name) => [['financial_reports.view'], 'GET', "/financial-reports/{$name}{$period}", []], ['income', 'expenses', 'summary', 'assistance-payments']),
            [$view, 'GET', '/financial-transactions', []],
            [$view, 'GET', $transaction, []],
            [['financial_transactions.record_income'], 'POST', '/financial-transactions', $this->entry('income', $box, 5)],
            [['financial_transfers.record'], 'POST', '/financial-transfers', $this->transfer($box, $other, 5)],
            [['financial_transactions.reverse'], 'POST', "/financial-transactions/{$income}/reverse", $this->reversal()],
            [$manage, 'PATCH', $transaction, $opening],
            [$post, 'POST', "{$transaction}/post", ['version' => 1]],
            [$post, 'POST', "{$transaction}/cancel", []],
            // Refused with only one of the two in DocumentUploadTest.
            [[...$view, 'financial_documents.upload'], 'POST', "{$transaction}/documents", []],
            // With only some of them in DocumentAccessTest.
            [[...$view, 'financial_documents.view'], 'GET', "{$transaction}/documents", []],
            [[...$view, 'financial_documents.view', 'financial_documents.view_sensitive'], 'GET', "{$document}/download", []],
            [[...$view, 'financial_documents.view', 'financial_documents.view_sensitive'], 'GET', "{$document}/history", []],
            [[...$view, 'financial_documents.view', 'financial_documents.view_sensitive'], 'POST', "{$document}/sensitivity", ['is_sensitive' => true]],
            [['financial_documents.manage_rules'], 'GET', '/financial-documents/scanning', []],
            [[...$view, 'financial_documents.view', 'financial_documents.view_sensitive', 'financial_documents.accept'], 'POST', "{$document}/accept", ['version' => 1]],
            [[...$view, 'financial_documents.view', 'financial_documents.view_sensitive', 'financial_documents.accept'], 'POST', "{$document}/reject", ['reason' => 'x']],
            [[...$view, 'financial_documents.view', 'financial_documents.view_sensitive', 'financial_documents.accept'], 'POST', "{$document}/withdraw", ['reason' => 'x']],
            [[...$view, 'financial_documents.view'], 'GET', '/financial-documents/missing', []],
            [$view, 'GET', "{$transaction}/evidence", []],
            [[...$view, 'financial_documents.upload'], 'POST', "{$document}/remove", []],
            [[...$view, 'financial_documents.upload'], 'POST', "{$document}/restore", []],
            [[...$view, 'financial_documents.view', 'financial_documents.view_sensitive', 'financial_documents.delete'], 'POST', "{$document}/deletion", ['ground' => 'must_not_be_here', 'reason' => 'x']],
            [[...$view, 'financial_documents.view', 'financial_documents.view_sensitive', 'financial_documents.delete'], 'POST', "{$document}/deletion/confirm", ['request_id' => (string) Str::uuid()]],
            [[...$view, 'financial_documents.view', 'financial_documents.view_sensitive', 'financial_documents.delete'], 'POST', "{$document}/deletion/decline", ['request_id' => (string) Str::uuid(), 'reason' => 'x']],
            [[...$view, 'financial_documents.view', 'financial_documents.delete'], 'GET', '/financial-documents/deletion-requests', []],
            [[...$view, 'financial_documents.view', 'financial_documents.delete'], 'GET', '/financial-documents/past-period', []],
            [[...$view, 'financial_documents.view', 'financial_documents.manage_rules'], 'GET', "{$transaction}/document-hold", []],
            [[...$view, 'financial_documents.view', 'financial_documents.manage_rules'], 'POST', "{$transaction}/document-hold", ['is_on_hold' => true, 'reason' => 'x']],
            [['financial_documents.manage_rules'], 'GET', '/financial-document-periods', []],
            [['financial_documents.manage_rules'], 'POST', '/financial-document-periods', ['years' => 5]],
            [['financial_documents.manage_rules'], 'GET', '/financial-document-rules', []],
            [['financial_documents.manage_rules'], 'POST', '/financial-document-rules', ['kind' => 'expense', 'amount_from' => 0, 'mode' => 'follow_up']],
        ];
    }

    /** Its record only, without a file. */
    private function document(string $transaction): string
    {
        return $this->withDatabaseTenant($this->tenantA, function () use ($transaction) {
            [$own, $id] = [['tenant_id' => $this->tenantA->id], (string) Str::uuid()];
            DB::table('documents')->insert([...$own, 'id' => $id, 'storage' => 'local', 'encryption_key' => 'test', 'original_name' => 'x.pdf', 'mime_type' => 'application/pdf',
                'size_bytes' => 5, 'sha256' => str_repeat('a', 64), 'client_reference' => (string) Str::uuid(), 'uploaded_by_user_id' => $this->admin->id]);
            DB::table('financial_transaction_documents')->insert([...$own, 'document_id' => $id, 'financial_transaction_id' => $transaction]);
            DB::table('document_events')->insert([...$own, 'document_id' => $id, 'event' => 'uploaded', 'actor_user_id' => $this->admin->id]);

            return $id;
        });
    }
}
