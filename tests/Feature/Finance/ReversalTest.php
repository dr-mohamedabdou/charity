<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;

class ReversalTest extends FinanceTestCase
{
    public function test_a_correction_undoes_the_original_and_leaves_it_as_it_was(): void
    {
        $box = $this->account();
        $this->postDraft($this->opening($box, 100));
        $other = $this->account('BOX2');
        foreach ([$this->recorded('income', $box, 30), $this->recorded('expense', $box, 30), $this->act(TransactionService::class, 'recordTransfer', $this->admin, $this->transfer($box, $other, 30))] as $draft) {
            $original = $this->postDraft($draft);
            $before = $this->rowOf($original);
            $reversal = $this->reversed($original);
            $this->assertSame(['draft', $original->type, '30.00', $original->category_id, $original->branch_id, '2026-06-10', $original->destination_account_id, $original->source_account_id],
                [$reversal->status->value, $reversal->type, $reversal->amount, $reversal->category_id, $reversal->branch_id, $reversal->transaction_date->toDateString(), $reversal->source_account_id, $reversal->destination_account_id]);
            $this->assertNotSame(10000, $this->balance($box));

            $this->postDraft($reversal);
            $this->assertSame([10000, 0], [$this->balance($box), $this->balance($other)]);
            $this->assertEquals($before, $this->rowOf($original));
            $this->assertInvalid('status', fn () => $this->reversed($original));
            $this->assertInvalid('status', fn () => $this->reversed($reversal));
        }
    }

    public function test_a_reversal_needs_two_people_even_for_income(): void
    {
        $income = $this->postDraft($this->recorded('income', $this->account(), 30), $this->admin);
        $reversal = $this->reversed($income);
        $this->assertForbidden(fn () => $this->postDraft($reversal, $this->admin));
        $this->assertSqlState('23514', fn () => $this->postDirectly($reversal->id, $this->admin));
        $this->postDraft($reversal);
    }

    public function test_only_what_is_posted_is_reversed_and_a_cancelled_reversal_leaves_room(): void
    {
        $draft = $this->recorded('income', $this->account(), 30);
        $this->assertInvalid('status', fn () => $this->reversed($draft));
        $this->postDraft($draft);
        $first = $this->reversed($draft);
        $this->assertInvalid('status', fn () => $this->reversed($draft));
        $this->assertInvalid('status', fn () => $this->act(TransactionService::class, 'update', $this->admin, $first, $this->entry('income', $this->account('X'), 1)));
        $this->act(TransactionService::class, 'cancel', $this->admin, $first);
        $this->postDraft($this->reversed($draft));
    }

    public function test_a_refund_is_dated_when_the_money_returned_and_may_use_another_account(): void
    {
        [$box, $shared, $elsewhere] = [$this->account(), $this->account('ORG', ['branch_id' => null]), $this->account('A2', ['branch_id' => $this->branches['A2']])];
        $this->postDraft($this->opening($box, 100));
        $expense = $this->postDraft($this->recorded('expense', $box, 40));
        $refund = fn (array $attributes) => $this->reversed($expense, 'refund', ['transaction_date' => '2026-06-14', ...$attributes]);

        foreach (['2026-06-09', '2026-06-16', null] as $date) {
            $this->assertInvalid('transaction_date', fn () => $refund(['transaction_date' => $date]));
        }
        $this->assertInvalid('account_id', fn () => $refund(['account_id' => $elsewhere->id]));
        $this->assertInvalid('account_id', fn () => $refund(['account_id' => 'x']));
        $this->assertInvalid('transaction_date', fn () => $this->reversed($expense, 'correction', ['transaction_date' => '2026-06-14']));
        $this->assertInvalid('account_id', fn () => $this->reversed($expense, 'correction', ['account_id' => $shared->id]));
        $this->assertInvalid('reason', fn () => $this->reversed($expense, 'correction', ['reason' => ' ']));
        $this->assertInvalid('kind', fn () => $this->reversed($expense, 'x'));

        $director = $this->createAdministrator($this->tenantA, 'director@a.test');
        $posted = $this->postDraft($refund(['account_id' => $shared->id]), $director);
        $this->assertSame(['2026-06-14', $this->branches['A1'], $expense->category_id], [$posted->transaction_date->toDateString(), $posted->branch_id, $posted->category_id]);
        $this->assertSame([6000, 4000], [$this->balance($box), $this->balance($shared)]);

        // Money that moved between accounts, or was there at the start, does not come back.
        $transfer = $this->postDraft($this->act(TransactionService::class, 'recordTransfer', $this->admin, $this->transfer($box, $shared, 1)), $director);
        $this->assertInvalid('kind', fn () => $this->reversed($transfer, 'refund', ['transaction_date' => '2026-06-14']));
    }

    public function test_a_reversal_cannot_take_money_that_was_spent(): void
    {
        $box = $this->account();
        $income = $this->postDraft($this->recorded('income', $box, 100));
        $this->postDraft($this->recorded('expense', $box, 60));
        $reversal = $this->reversed($income);
        $this->assertInvalid('amount', fn () => $this->postDraft($reversal));
        $this->assertSqlState('23514', fn () => $this->postDirectly($reversal->id));

        // Recording the right amount first makes room.
        $this->postDraft($this->recorded('income', $box, 1000));
        $this->postDraft($reversal);
        $this->assertSame(94000, $this->balance($box));
    }

    public function test_a_wrong_opening_balance_can_be_replaced_after_money_was_spent(): void
    {
        $box = $this->account();
        $wrong = $this->postDraft($this->opening($box, 100));
        $this->postDraft($this->recorded('expense', $box, 60));
        $right = $this->opening($box, 1000);
        $this->assertInvalid('type', fn () => $this->postDraft($right));
        $reversal = $this->reversed($wrong);
        $this->assertInvalid('amount', fn () => $this->postDraft($reversal));
        // A reversal that only waits does not make room.
        $this->assertInvalid('type', fn () => $this->postDraft($right));
        $this->assertSqlState('23514', fn () => $this->postDirectly($right->id));

        $together = fn (FinancialTransaction $draft, FinancialTransaction $with, ?User $actor = null) => $this->act(TransactionService::class, 'post', $actor ?? $this->poster, $draft, ['version' => 1, 'with_reversal_id' => $with->id]);
        // Only with the reversal of this account's own opening balance.
        $other = $this->account('BOX2');
        $foreign = $this->reversed($this->postDraft($this->opening($other, 5)));
        foreach ([[$right, $foreign], [$right, $wrong], [$right, $right], [$reversal, $reversal], [$this->recorded('income', $box, 5), $reversal]] as [$draft, $with]) {
            $this->assertInvalid('with_reversal_id', fn () => $together($draft, $with));
        }
        $this->assertForbidden(fn () => $together($right, $reversal, $this->admin));

        // The new one must still cover what was spent.
        $small = $this->opening($box, 50);
        $this->assertInvalid('amount', fn () => $together($small, $reversal));
        $late = $this->opening($box, 1000, ['transaction_date' => '2026-06-11']);
        $this->assertInvalid('transaction_date', fn () => $together($late, $reversal));
        $this->assertSame(4000, $this->balance($box));

        $this->assertSame('posted', $together($right, $reversal)->status->value);
        $this->assertSame(94000, $this->balance($box));
        $this->assertSame('posted', $this->fresh($reversal)->status->value);
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame(range(1, 5), DB::table('financial_transactions')->whereNotNull('transaction_number')->orderBy('transaction_number')->pluck('transaction_number')->all()));
        $another = $this->opening($box, 5);
        $this->assertInvalid('type', fn () => $this->postDraft($another));
        $this->assertSqlState('23514', fn () => $this->postDirectly($another->id));

        // Without any spending they can be posted one after the other, even with a later date.
        $this->postDraft($foreign);
        $this->assertSame('posted', $this->postDraft($this->opening($other, 7, ['transaction_date' => '2026-06-12']))->status->value);
    }

    public function test_the_person_who_recorded_the_reversal_does_not_post_the_pair(): void
    {
        $box = $this->account();
        $reversal = $this->reversed($this->postDraft($this->opening($box, 100)));
        $colleague = $this->createAdministrator($this->tenantA, 'colleague@a.test');
        $right = $this->opening($box, 1000, actor: $colleague);
        $this->assertForbidden(fn () => $this->act(TransactionService::class, 'post', $this->admin, $right, ['version' => 1, 'with_reversal_id' => $reversal->id]));
        $this->assertSame(10000, $this->balance($box));
    }

    public function test_a_reversal_needs_active_accounts(): void
    {
        $box = $this->account();
        $income = $this->postDraft($this->recorded('income', $box, 10));
        $this->postDraft($this->recorded('expense', $box, 10));
        $this->act(AccountService::class, 'deactivate', $this->admin, $box, ['reason' => 'x']);
        $this->assertInvalid('account', fn () => $this->reversed($income));
    }

    public function test_balances_agree_with_a_separate_calculation_after_reversals(): void
    {
        mt_srand(7);
        $accounts = [$this->account('A', ['type' => 'bank', 'allows_overdraft' => true]), $this->account('B', ['type' => 'bank', 'allows_overdraft' => true])];
        $method = ['method' => 'other'];
        $expected = [0, 0];
        for ($i = 0; $i < 24; $i++) {
            [$one, $amount] = [mt_rand(0, 1), mt_rand(1, 99999)];
            [$draft, $change] = match (mt_rand(0, 2)) {
                0 => [$this->recorded('income', $accounts[$one], $amount / 100, $method), [$one => $amount]],
                1 => [$this->recorded('expense', $accounts[$one], $amount / 100, $method), [$one => -$amount]],
                2 => [$this->act(TransactionService::class, 'recordTransfer', $this->admin, $this->transfer($accounts[$one], $accounts[1 - $one], $amount / 100)), [$one => -$amount, 1 - $one => $amount]],
            };
            $posted = $this->postDraft($draft);
            $isReversed = mt_rand(0, 2) === 0;
            if ($isReversed) {
                $this->postDraft($this->reversed($posted));
            }
            foreach ($isReversed ? [] : $change as $index => $difference) {
                $expected[$index] += $difference;
            }
        }
        $this->assertSame($expected, array_map($this->balance(...), $accounts));
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertGreaterThan(3, DB::table('financial_transactions')->whereNotNull('reverses_transaction_id')->count()));
    }

    private function rowOf(FinancialTransaction $transaction): object
    {
        return $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_transactions')->find($transaction->id));
    }
}
