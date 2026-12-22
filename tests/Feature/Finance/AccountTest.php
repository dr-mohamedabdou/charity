<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\CategoryService;
use Illuminate\Support\Facades\DB;

class AccountTest extends FinanceTestCase
{
    public function test_each_type_of_account_has_its_own_details(): void
    {
        $box = $this->account('BOX');
        $this->assertSame(['cashbox', 'EGP', $this->branches['A1'], true], [$box->type->value, $box->currency, $box->branch_id, $box->is_active]);
        $bank = $this->account('BANK', ['type' => 'bank', 'branch_id' => null, 'bank_name' => 'Invented Bank', 'account_number' => '1234567890', 'allows_overdraft' => true]);
        $this->assertNull($bank->branch_id);
        $this->account('WALLET', ['type' => 'e_wallet', 'account_number' => '01000000000']);

        foreach ([
            'code' => ['code' => 'BOX'], 'type' => ['type' => 'x'], 'bank_name' => ['bank_name' => 'x'], 'account_number' => ['account_number' => 'x'],
            'allows_overdraft' => ['type' => 'e_wallet', 'allows_overdraft' => true], 'branch_id' => ['branch_id' => 'x'],
        ] as $field => $attributes) {
            $this->assertInvalid($field, fn () => $this->account('X', $attributes));
        }

        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('branches')->where('id', $this->branches['A2'])->update(['is_active' => false]));
        $this->assertInvalid('branch_id', fn () => $this->account('X', ['branch_id' => $this->branches['A2']]));
    }

    public function test_changes_are_kept_and_the_basics_are_permanent(): void
    {
        $account = $this->account('BANK', ['type' => 'bank', 'account_number' => '1234567890']);
        $update = fn (array $attributes) => $this->act(AccountService::class, 'update', $this->admin, $account, $attributes);
        foreach (['type' => 'cashbox', 'code' => 'x', 'branch_id' => $this->branches['A2'], 'currency' => 'USD'] as $field => $value) {
            $this->assertInvalid($field, fn () => $update([$field => $value]));
        }

        $update(['name' => 'Renamed', 'account_number' => '9876543210']);
        $update(['name' => 'Renamed']);
        $events = $this->asTenant($this->tenantA, fn () => $account->events()->get());
        $this->assertSame(['created', 'changed'], $events->pluck('event')->all());
        $this->assertEquals(['name' => ['from' => 'Account BANK', 'to' => 'Renamed'], 'account_number' => ['from' => '…7890', 'to' => '…3210']], $events[1]->changes);
        $this->assertSame('…', AccountService::masked('12345678'));
    }

    public function test_an_account_is_deactivated_only_when_empty(): void
    {
        $account = $this->account();
        $end = fn () => $this->act(AccountService::class, 'deactivate', $this->admin, $account, ['reason' => 'Invented']);
        $draft = $this->opening($account);
        $this->assertInvalid('is_active', $end);
        $this->postDraft($draft);
        $this->assertInvalid('is_active', $end);
        $this->postDirectly($this->draft($account, null, 100));

        $this->assertInvalid('reason', fn () => $this->act(AccountService::class, 'deactivate', $this->admin, $account, []));
        $this->assertFalse($end()->is_active);
        $this->assertInvalid('is_active', $end);
        $this->assertInvalid('account', fn () => $this->opening($account));
        $this->assertInvalid('account', fn () => $this->assignTo($account, $this->poster));
        $this->act(AccountService::class, 'reactivate', $this->admin, $account, ['reason' => 'Needed again']);
        $this->asTenant($this->tenantA, fn () => $this->assertSame([['deactivated', 'Invented'], ['reactivated', 'Needed again']],
            $account->events()->where('event', '<>', 'created')->get()->map(fn ($e) => [$e->event, $e->reason])->all()));
    }

    public function test_an_account_has_one_custodian_at_a_time_and_keeps_the_former_ones(): void
    {
        $account = $this->account();
        [$first, $second, $third] = array_map(fn ($name) => $this->createUser($this->tenantA, "{$name}@a.test", [], ['A1']), ['first', 'second', 'third']);
        $assignment = $this->assignTo($account, $first, true);
        $this->assignTo($account, $second);
        $this->assertInvalid('user_id', fn () => $this->assignTo($account, $second));
        $this->assertInvalid('is_custodian', fn () => $this->assignTo($account, $third, true));

        $end = fn () => $this->act(AccountService::class, 'endAssignment', $this->admin, $assignment);
        $end();
        $this->assertInvalid('ended_at', $end);
        $this->assignTo($account, $third, true);
        $this->asTenant($this->tenantA, fn () => $this->assertSame([[$first->id, true], [$second->id, false], [$third->id, false]],
            $account->assignments()->get()->map(fn ($a) => [$a->user_id, $a->ended_at !== null])->all()));

        // Only people who can reach the branch, or the whole organization.
        $elsewhere = $this->createUser($this->tenantA, 'elsewhere@a.test', [], ['A2']);
        $inactive = $this->createUser($this->tenantA, 'inactive@a.test', [], ['A1'], ['is_active' => false]);
        $foreign = $this->createUser($this->tenantB, 'foreign@b.test', [], ['B1']);
        foreach ([$elsewhere, $inactive, $foreign] as $user) {
            $this->assertInvalid('user_id', fn () => $this->assignTo($account, $user));
        }
        $this->assertInvalid('user_id', fn () => $this->assignTo($this->account('ORG', ['branch_id' => null]), $second));
    }

    public function test_categories_keep_their_code_and_direction(): void
    {
        $category = $this->act(CategoryService::class, 'create', $this->admin, ['code' => 'DON', 'name' => 'Donations', 'direction' => 'income']);
        $update = fn (array $attributes) => $this->act(CategoryService::class, 'update', $this->admin, $category, $attributes);
        $this->assertSame('Gifts', $update(['name' => 'Gifts', 'is_active' => false])->name);
        $this->assertInvalid('direction', fn () => $update(['direction' => 'expense']));
        $this->assertInvalid('code', fn () => $update(['code' => 'x']));
        $this->assertInvalid('code', fn () => $this->act(CategoryService::class, 'create', $this->admin, ['code' => 'DON', 'name' => 'x', 'direction' => 'income']));
        $this->assertInvalid('direction', fn () => $this->act(CategoryService::class, 'create', $this->admin, ['code' => 'x', 'name' => 'x', 'direction' => 'transfer']));
    }
}
