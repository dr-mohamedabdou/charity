<?php

namespace Tests\Feature\Finance;

use App\Domain\Assistance\Services\DistributionService;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\ClosingService;
use App\Domain\Finance\Services\ReversalService;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What can be posted before the setup, what is reserved after it, and what a rollback would lose. */
class BeforeSetupTest extends PaymentTestCase
{
    private User $poster;

    protected function setUp(): void
    {
        parent::setUp();

        $this->poster = $this->createUser($this->tenantA, 'poster@a.test', ['financial_transactions.post', 'financial_accounts.oversee'], ['A1']);
    }

    public function test_only_corrections_are_posted_before_the_setup(): void
    {
        [$box, $other] = [$this->account(), $this->account('OTHER')];
        [$mistake, $refunded] = [$this->old($box, 500), $this->old($box, 40)];
        $entry = fn (string $type) => $this->record(['type' => $type, 'account_id' => $box->id, 'category_id' => $this->category($type, 'other'), 'method' => 'cash']);
        $drafts = [
            $entry('income'),
            $entry('expense'),
            $this->act(TransactionService::class, 'recordTransfer', $this->admin, [...$this->input(), 'source_account_id' => $box->id, 'destination_account_id' => $other->id]),
            $this->act(TransactionService::class, 'recordOpeningBalance', $this->admin, $other, $this->input()),
            $this->undo($refunded, ['kind' => 'refund', 'transaction_date' => '2026-06-16']),
        ];
        foreach ($drafts as $draft) {
            $this->assertInvalid('status', fn () => $this->confirm($draft));
            $this->assertSqlState('23514', fn () => $this->withDatabaseTenant($this->tenantA, fn () => $this->markPosted($draft->id)));
        }

        // A correction needs the rights and two people, as always.
        $correction = $this->undo($mistake);
        $this->grantAll($this->admin);
        $this->assertForbidden(fn () => $this->confirm($correction, $this->admin));
        $this->assertSqlState('23514', fn () => $this->withDatabaseTenant($this->tenantA, fn () => $this->markPosted($correction->id, $this->admin->id)));
        $all = ['financial_transactions.post', 'financial_accounts.oversee'];
        foreach ([$this->createUser($this->tenantA, 'p1@a.test', [$all[0]], ['A1']), $this->createUser($this->tenantA, 'p2@a.test', [$all[1]], ['A1']), $this->createUser($this->tenantA, 'p3@a.test', $all, ['A2'])] as $actor) {
            $this->assertForbidden(fn () => $this->confirm($correction, $actor));
        }
        $before = array_values(array_filter($this->rows('financial_transactions'), fn ($row) => $row->id !== $correction->id));
        $this->assertSame('posted', $this->confirm($correction)->status->value);
        $this->assertSame(4000, $this->balance($box));
        $this->assertEquals($before, array_values(array_filter($this->rows('financial_transactions'), fn ($row) => $row->id !== $correction->id)));

        // The other one still prevents a setup, until it is corrected as well.
        $this->act(TransactionService::class, 'cancel', $this->admin, $drafts[4]);
        $this->assertInvalid('starts_on', fn () => $this->setUpFinance(['pending_drafts' => 4]));
        $this->confirm($this->undo($refunded));
        $this->setUpFinance(['pending_drafts' => 4]);
        $this->assertSame(0, $this->balance($box));
        // Now the others can be posted, on open days.
        $this->assertSame('posted', $this->confirm($entry('income'))->status->value);
    }

    /** Money that really came back is no mistake, so both transactions still stand. */
    public function test_a_refund_posted_earlier_still_prevents_a_setup(): void
    {
        $box = $this->account();
        $original = $this->old($box, 500);
        $this->old($box, 500, ['destination_account_id' => null, 'source_account_id' => $box->id, 'branch_id' => $box->branch_id, 'reverses_transaction_id' => $original->id, 'reversal_kind' => 'refund', 'reversal_reason' => 'x']);
        $input = $this->setupInput();
        $this->assertInvalid('starts_on', fn () => $this->setUpFinance());
        $this->assertSqlState('23514', fn () => $this->withDatabaseTenant($this->tenantA, function () use ($input) {
            DB::table('financial_closings')->insert(['tenant_id' => $this->tenantA->id, 'closed_through' => '2026-06-17', 'closed_by_user_id' => $this->admin->id]);
            DB::table('financial_setups')->insert(['tenant_id' => $this->tenantA->id, 'starts_on' => '2026-06-18', 'assistance_category_id' => $input['assistance_category_id'], 'refund_category_id' => $input['refund_category_id'], 'set_up_by_user_id' => $this->admin->id]);
        }));
    }

    public function test_the_setup_of_another_tenant_changes_nothing(): void
    {
        $user = $this->createUser($this->tenantB, 'b@b.test')->id;
        $this->withDatabaseTenant($this->tenantB, function () use ($user) {
            [$expense, $income] = array_map(fn ($direction) => DB::table('financial_categories')->insertGetId(['tenant_id' => $this->tenantB->id, 'code' => $direction, 'name' => 'n', 'direction' => $direction]), ['expense', 'income']);
            DB::table('financial_closings')->insert(['tenant_id' => $this->tenantB->id, 'closed_through' => '2026-05-31', 'closed_by_user_id' => $user]);
            DB::table('financial_setups')->insert(['tenant_id' => $this->tenantB->id, 'starts_on' => '2026-06-01', 'assistance_category_id' => $expense, 'refund_category_id' => $income, 'set_up_by_user_id' => $user]);
        });
        $draft = $this->record(['type' => 'income', 'account_id' => $this->account()->id, 'category_id' => $this->category('income', 'other'), 'method' => 'cash']);
        $this->assertInvalid('status', fn () => $this->confirm($draft));
        $this->assertSqlState('23514', fn () => $this->withDatabaseTenant($this->tenantA, fn () => $this->markPosted($draft->id)));
    }

    public function test_corrected_mistakes_do_not_prevent_an_opening_balance(): void
    {
        $box = $this->account();
        $this->confirm($this->undo($this->old($box, 500)));
        $this->setUpFinance();
        $this->assertSame('posted', $this->openWith($box, 700)->status->value);
        $this->assertSame(70000, $this->balance($box));

        // The same on open days. Whatever still stands before the opening balance prevents it.
        foreach ([
            ['correction', '2026-06-18', true, null], ['correction', '2026-06-19', false, null], ['refund', '2026-06-18', false, null], ['refund', '2026-06-18', false, $box], [null, null, false, null],
        ] as $i => [$kind, $date, $isPossible, $from]) {
            $account = $this->account("BOX{$i}");
            $id = $this->posted($account, 5, '2026-06-18');
            // A draft does not count.
            $this->record(['type' => 'income', 'account_id' => $account->id, 'category_id' => $this->category('income', 'other'), 'method' => 'cash', 'transaction_date' => '2026-06-18']);
            if ($kind !== null) {
                $this->posted($account, 5, $date, ['destination_account_id' => null, 'source_account_id' => ($from ?? $account)->id, 'branch_id' => $account->branch_id, 'reverses_transaction_id' => $id, 'reversal_reason' => 'x', 'reversal_kind' => $kind]);
            }
            if ($isPossible) {
                $this->openWith($account, 5, '2026-06-19');
            } else {
                $this->assertInvalid('transaction_date', fn () => $this->openWith($account, 5, '2026-06-19'));
                $draft = $this->asTenant($this->tenantA, fn () => FinancialTransaction::where('type', 'opening_balance')->where('destination_account_id', $account->id)->firstOrFail()->id);
                $this->assertSqlState('23514', fn () => $this->withDatabaseTenant($this->tenantA, fn () => $this->markPosted($draft)));
            }
        }
    }

    public function test_only_deliveries_use_the_category_of_assistance(): void
    {
        $box = $this->account();
        $old = $this->old($box, 500);
        $spent = $this->old($box, 5, ['type' => 'expense', 'source_account_id' => $box->id, 'destination_account_id' => null, 'category_id' => $this->category('expense')]);
        $entry = fn (array $attributes = []) => ['type' => 'expense', 'account_id' => $box->id, 'category_id' => $this->category('expense'), 'method' => 'cash', ...$attributes];
        $draft = $this->record($entry(['transaction_date' => '2026-06-16']));
        $this->setUpFinance(['starts_on' => '2026-06-16', 'pending_drafts' => 0]);

        $this->assertInvalid('category_id', fn () => $this->record($entry()));
        $this->assertInvalid('category_id', fn () => $this->act(TransactionService::class, 'update', $this->admin, $draft, [...$this->input(), ...$entry()]));
        $this->assertInvalid('category_id', fn () => $this->confirm($draft));
        $this->assertSqlState('23514', fn () => $this->withDatabaseTenant($this->tenantA, fn () => $this->markPosted($draft->id)));
        // Another category is fine, and so are the correction of an older one and income from what came back.
        $this->act(TransactionService::class, 'update', $this->admin, $draft, [...$this->input(), ...$entry(['category_id' => $this->category('expense', 'other')])]);
        $this->confirm($draft);
        $this->confirm($this->undo($spent));
        $this->confirm($this->record(['type' => 'income', 'account_id' => $box->id, 'category_id' => $this->category('income'), 'method' => 'cash']));
        $this->assertSame(50000, $this->balance($box));
        $this->assertSame('posted', $this->asTenant($this->tenantA, fn () => $old->fresh()->status->value));
    }

    public function test_a_rollback_is_refused_before_anything_is_lost(): void
    {
        $this->deliver($this->request, [$this->money->id => 10], ['distributed_on' => '2026-06-17']);
        $this->setUpFinance();
        $state = fn () => [$this->owner()->table('migrations')->orderBy('id')->pluck('migration')->all(),
            $this->owner()->select("select table_name, column_name from information_schema.columns where table_schema = 'public' order by 1, 2"),
            $this->owner()->select('select tgrelid::regclass::text, tgname from pg_trigger where not tgisinternal order by 1, 2'), $this->rows('financial_setups'), $this->rows('assistance_distributions')];
        $complete = $state();
        $rollBack = fn (int $steps) => Artisan::call('migrate:rollback', ['--database' => 'pgsql_owner', '--force' => true, '--step' => $steps]);

        // Proving who is signed in, and what they may change, does not depend on finance, so it can be undone by itself.
        $rollBack(5);

        try {
            $before = $state();
            $this->assertCount(count($complete[0]) - 5, $before[0]);
            $this->assertSqlState('23514', fn () => $rollBack(12));
            $this->assertEquals($before, $state());
        } finally {
            Artisan::call('migrate', ['--database' => 'pgsql_owner', '--force' => true]);
        }

        $this->assertEquals($complete, $state());
    }

    public function test_what_a_closing_covered_cannot_be_lost_by_rolling_back(): void
    {
        $migration = '2027_01_01_000001_remember_what_a_closing_covered.php';
        $this->posted($this->account(), 5, '2026-06-17');
        $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-17']);
        $this->assertRollbackIsRefused($migration);

        // One of an earlier version, which did not record it, is kept as it is in both directions.
        $owner = $this->owner();
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_owner');
        $owner->beginTransaction();
        try {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $owner->table('financial_closings')->update(['last_transaction_number' => null, 'locked_at' => null]);
            $before = $owner->table('financial_closings')->get()->all();
            $migration = require database_path("migrations/{$migration}");
            $migration->down();
            $this->assertEquals(array_diff_key((array) $before[0], ['last_transaction_number' => 1, 'locked_at' => 1]), (array) $owner->table('financial_closings')->first());
            $migration->up();
            $this->assertEquals($before, $owner->table('financial_closings')->get()->all());
        } finally {
            $owner->rollBack();
            DB::setDefaultConnection($default);
        }
    }

    /** Back to the version before payments and forward again, with what an organization had by then. */
    public function test_rolling_back_and_forward_keeps_existing_records(): void
    {
        $box = $this->account();
        $this->confirm($this->undo($this->old($box, 500)));
        $this->old($box, 20);
        $this->record(['type' => 'income', 'account_id' => $box->id, 'category_id' => $this->category('income', 'other'), 'method' => 'cash']);
        $wrong = $this->deliver($this->request, [$this->money->id => 10], ['distributed_on' => '2026-06-17', 'payment_reference' => 'R']);
        $this->act(DistributionService::class, 'reverse', $this->admin, $wrong, ['reason' => 'x']);
        $this->deliver($this->request, [$this->money->id => 20], ['distributed_on' => '2026-06-17', 'delivery_method' => 'voucher']);
        $tables = ['financial_accounts', 'financial_transactions', 'financial_categories', 'assistance_requests', 'assistance_allocations', 'assistance_distributions', 'assistance_distribution_items'];
        $new = ['assistance_distribution_id', 'reversal_kind', 'replaces_distribution_id', 'returned_on', 'reversed_on', 'closings_before', 'before_voucher_accounts'];
        $owner = $this->owner();
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_owner');
        $owner->beginTransaction();

        try {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $read = fn () => array_map(fn ($table) => $owner->table($table)->orderBy('id')->get()->map(fn ($row) => array_diff_key((array) $row, array_flip($table === 'financial_transactions' ? array_diff($new, ['reversal_kind']) : $new)))->all(), $tables);
            $before = $read();
            $this->assertCount(4, $before[1]);
            $migrations = array_map(fn ($path) => require $path, [...glob(database_path('migrations/2026_12_31_*.php')), ...glob(database_path('migrations/2027_*.php'))]);
            $this->assertCount(21, $migrations);
            array_map(fn ($migration) => $migration->down(), array_reverse($migrations));
            $this->assertEquals($before, $read());
            array_map(fn ($migration) => $migration->up(), $migrations);
            $this->assertEquals($before, $read());
            // The voucher is one of those that are never paid.
            $this->assertSame([true, true], $owner->table('assistance_distributions')->pluck('before_voucher_accounts')->all());
        } finally {
            $owner->rollBack();
            DB::setDefaultConnection($default);
        }
    }

    /** Income posted by an earlier version, before the setup was required. */
    private function old(FinancialAccount $account, int $amount, array $attributes = []): FinancialTransaction
    {
        $id = $this->posted($account, $amount, '2026-06-16', $attributes);

        return $this->asTenant($this->tenantA, fn () => FinancialTransaction::findOrFail($id));
    }

    private function input(): array
    {
        return ['amount' => 5, 'transaction_date' => '2026-06-17', 'client_reference' => (string) Str::uuid()];
    }

    private function record(array $attributes): FinancialTransaction
    {
        $date = $this->rows('financial_setups') === [] ? [] : ['transaction_date' => '2026-06-19'];

        return $this->act(TransactionService::class, 'record', $this->admin, [...$this->input(), ...$date, ...$attributes]);
    }

    private function undo(FinancialTransaction $original, array $attributes = []): FinancialTransaction
    {
        return $this->act(ReversalService::class, 'reverse', $this->admin, $original, ['kind' => 'correction', 'reason' => 'x', 'client_reference' => (string) Str::uuid(), ...$attributes]);
    }

    private function confirm(FinancialTransaction $transaction, ?User $actor = null): FinancialTransaction
    {
        return $this->act(TransactionService::class, 'post', $actor ?? $this->poster, $transaction, ['version' => $this->fresh($transaction)->version]);
    }

    private function openWith(FinancialAccount $account, int $amount, string $date = '2026-06-18'): FinancialTransaction
    {
        return $this->confirm($this->act(TransactionService::class, 'recordOpeningBalance', $this->admin, $account, [...$this->input(), 'amount' => $amount, 'transaction_date' => $date]));
    }

    private function grantAll(User $user): void
    {
        $this->asTenant($this->tenantA, fn () => $this->attachRole($user, $this->createRole('all', ['financial_transactions.post', 'financial_accounts.oversee'])));
    }
}
