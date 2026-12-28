<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Services\CategoryService;
use App\Domain\Finance\Services\TransactionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class IncomeExpenseTransferTest extends FinanceTestCase
{
    public function test_income_and_expenses_change_the_balance_once_posted(): void
    {
        $box = $this->account();
        $income = $this->recorded('income', $box, '250.75', ['counterparty_name' => 'Invented giver', 'reference' => 'R-1', 'description' => 'x']);
        $expense = $this->recorded('expense', $box, '50.25');
        $this->assertSame([null, $box->id, $this->branches['A1'], 'cash', 'Invented giver', 'R-1'],
            [$income->source_account_id, $income->destination_account_id, $income->branch_id, $income->method->value, $income->counterparty_name, $income->reference]);
        $this->assertSame([$box->id, null], [$expense->source_account_id, $expense->destination_account_id]);
        $this->assertSame(0, $this->balance($box));

        $this->postDraft($income);
        $this->postDraft($expense);
        $this->assertSame(20050, $this->balance($box));
        $tooMuch = $this->recorded('expense', $box, '200.51');
        $this->assertInvalid('amount', fn () => $this->postDraft($tooMuch));
    }

    public function test_income_can_be_posted_by_its_recorder_but_an_expense_cannot(): void
    {
        $box = $this->account();
        $this->assertSame($this->admin->id, $this->postDraft($this->recorded('income', $box, 100), $this->admin)->posted_by_user_id);
        $expense = $this->recorded('expense', $box, 1);
        $transfer = $this->act(TransactionService::class, 'recordTransfer', $this->admin, $this->transfer($box, $this->account('BOX2'), 1));
        foreach ([$expense, $transfer] as $draft) {
            $this->assertForbidden(fn () => $this->postDraft($draft, $this->admin));
            $this->assertSqlState('23514', fn () => $this->postDirectly($draft->id, $this->admin));
            $this->postDraft($draft);
        }
    }

    public function test_input_is_checked(): void
    {
        $box = $this->account();
        $inactive = $this->act(CategoryService::class, 'create', $this->admin, ['code' => 'OLD', 'name' => 'x', 'direction' => 'income', 'is_active' => false]);
        foreach ([
            ['type', ['type' => 'transfer']], ['type', ['type' => null]], ['account_id', ['account_id' => null]], ['account', ['account_id' => (string) Str::uuid()]],
            ['amount', ['amount' => 0]], ['amount', ['amount' => -1]], ['amount', ['amount' => '1.001']], ['amount', ['amount' => 'NaN']], ['amount', ['amount' => '1000000000']],
            ['transaction_date', ['transaction_date' => '2026-06-16']], ['transaction_date', ['transaction_date' => null]],
            ['category_id', ['category_id' => null]], ['category_id', ['category_id' => $this->category('expense')]], ['category_id', ['category_id' => $inactive->id]],
            ['method', ['method' => null]], ['method', ['method' => 'cheque']], ['method', ['method' => 'voucher']],
            ['branch_id', ['branch_id' => $this->branches['A2']]], ['client_reference', ['client_reference' => null]],
        ] as [$field, $attributes]) {
            $this->assertInvalid($field, fn () => $this->recorded('income', $box, 5, $attributes));
        }

        $bank = $this->account('BANK', ['type' => 'bank']);
        $this->assertInvalid('method', fn () => $this->recorded('income', $bank, 5));
        $this->assertSame('cheque', $this->recorded('income', $bank, 5, ['method' => 'cheque'])->method->value);
    }

    public function test_an_organization_account_names_the_branch_it_is_used_for(): void
    {
        $shared = $this->account('ORG', ['branch_id' => null]);
        $this->assertNull($this->recorded('income', $shared, 5)->branch_id);
        $this->assertSame($this->branches['A2'], $this->recorded('expense', $shared, 5, ['branch_id' => $this->branches['A2']])->branch_id);
        $forgotten = $this->entry('income', $shared, 5);
        unset($forgotten['branch_id']);
        $this->assertInvalid('branch_id', fn () => $this->act(TransactionService::class, 'record', $this->admin, $forgotten));
        $this->assertInvalid('branch_id', fn () => $this->recorded('income', $shared, 5, ['branch_id' => $this->branches['B1']]));
    }

    public function test_the_same_submission_is_saved_once(): void
    {
        $box = $this->account();
        $entry = $this->entry('income', $box, 5);
        $record = fn () => $this->act(TransactionService::class, 'record', $this->admin, $entry);
        $record();
        $this->assertInvalid('client_reference', $record);
        $this->assertInvalid('client_reference', fn () => $this->act(TransactionService::class, 'recordTransfer', $this->admin,
            $this->transfer($box, $this->account('BOX2'), 5, ['client_reference' => $entry['client_reference']])));
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame(1, DB::table('financial_transactions')->count()));
    }

    public function test_a_draft_is_corrected_by_its_recorder(): void
    {
        [$box, $other] = [$this->account(), $this->account('ORG', ['branch_id' => null])];
        $draft = $this->recorded('expense', $box, 5);
        $update = fn (array $attributes, $actor = null) => $this->act(TransactionService::class, 'update', $actor ?? $this->admin, $draft, $attributes);
        $changed = $update($this->entry('expense', $other, 6, ['branch_id' => $this->branches['A2']]));
        $this->assertSame([$other->id, '6.00', $this->branches['A2'], 2], [$changed->source_account_id, $changed->amount, $changed->branch_id, $changed->version]);
        // The type stays, whatever is sent.
        $this->assertInvalid('category_id', fn () => $update($this->entry('income', $box, 5)));

        $colleague = $this->createAdministrator($this->tenantA, 'colleague@a.test');
        $this->assertForbidden(fn () => $update($this->entry('expense', $box, 5), $colleague));

        // A category that was deactivated meanwhile can stay, but not be chosen.
        $this->asTenant($this->tenantA, fn () => DB::table('financial_categories')->where('code', 'expense')->update(['is_active' => false]));
        $this->assertSame(3, $update($this->entry('expense', $box, 7))->version);
        $this->assertInvalid('category_id', fn () => $this->recorded('expense', $box, 5));
    }

    public function test_a_transfer_changes_both_accounts_or_neither(): void
    {
        [$box, $bank] = [$this->account(), $this->account('BANK', ['type' => 'bank', 'branch_id' => null])];
        $transfer = fn (FinancialAccount $from, FinancialAccount $to, $amount, array $attributes = []) => $this->act(TransactionService::class, 'recordTransfer', $this->admin, $this->transfer($from, $to, $amount, $attributes));
        $this->assertInvalid('destination_account_id', fn () => $transfer($box, $box, 5));
        $this->assertInvalid('destination_account_id', fn () => $transfer($box, $box, 5, ['destination_account_id' => strtoupper($box->id)]));
        $this->assertInvalid('account', fn () => $transfer($box, $bank, 5, ['destination_account_id' => (string) Str::uuid()]));

        $director = $this->createAdministrator($this->tenantA, 'director@a.test');
        $draft = $transfer($box, $bank, 80);
        $this->assertNull($draft->branch_id);
        $this->assertInvalid('amount', fn () => $this->postDraft($draft, $director));
        $this->assertSqlState('23514', fn () => $this->postDirectly($draft->id));
        $this->assertSame([0, 0], [$this->balance($box), $this->balance($bank)]);

        $this->postDraft($this->opening($box, 100));
        // Reaching one of the two accounts is not enough.
        $this->assertForbidden(fn () => $this->postDraft($draft));
        $this->postDraft($draft, $director);
        $this->assertSame([2000, 8000], [$this->balance($box), $this->balance($bank)]);
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame([['in', '80.00'], ['out', '-80.00']],
            DB::table('financial_movements')->where('transaction_id', $draft->id)->orderBy('direction')->get()->map(fn ($m) => [$m->direction, $m->change])->all()));

        // The other account's opening balance and status count too.
        $late = $this->account('LATE');
        $this->postDraft($this->opening($late, 1, ['transaction_date' => '2026-06-14']));
        $early = $transfer($box, $late, 1);
        $this->assertInvalid('transaction_date', fn () => $this->postDraft($early));
        $this->assertSqlState('23514', fn () => $this->postDirectly($early->id));
        $this->assertSame([2000, 100], [$this->balance($box), $this->balance($late)]);
    }
}
