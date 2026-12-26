<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Models\FinancialClosing;
use App\Domain\Finance\Services\ClosingService;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Identity\Models\User;
use Illuminate\Validation\ValidationException;

class ClosingTest extends FinanceTestCase
{
    protected bool $isSetUp = false;

    public function test_nothing_new_is_dated_in_closed_books(): void
    {
        $this->setUpFinance();
        [$box, $other] = [$this->account(), $this->account('BOX2')];
        $this->postDraft($this->recorded('income', $box, 100));
        $draft = $this->recorded('income', $box, 5, ['transaction_date' => '2026-06-12']);
        $this->close('2026-06-12', 1);

        $this->assertInvalid('transaction_date', fn () => $this->postDraft($draft));
        $this->assertSqlState('23514', fn () => $this->postDirectly($draft->id));
        foreach (['income', 'expense'] as $type) {
            $this->assertInvalid('transaction_date', fn () => $this->recorded($type, $box, 5, ['transaction_date' => '2026-06-12']));
        }
        $this->assertInvalid('transaction_date', fn () => $this->act(TransactionService::class, 'recordTransfer', $this->admin, $this->transfer($box, $other, 5, ['transaction_date' => '2026-06-12'])));
        $this->assertInvalid('transaction_date', fn () => $this->opening($other, 5, ['transaction_date' => '2026-06-12']));
        $this->assertSame(10000, $this->balance($box));

        // The draft can move to the first open day.
        $update = fn (string $date) => $this->act(TransactionService::class, 'update', $this->admin, $draft, $this->entry('income', $box, 5, ['transaction_date' => $date]));
        $this->assertInvalid('transaction_date', fn () => $update('2026-06-11'));
        $update('2026-06-13');
        $this->postDraft($draft);
        $this->assertSame(10500, $this->balance($box));
    }

    public function test_corrections_and_refunds_of_closed_days_are_dated_in_open_ones(): void
    {
        $this->setUpFinance();
        $box = $this->account();
        [$first, $second, $third, $fourth] = array_map(fn () => $this->postDraft($this->recorded('income', $box, 100)), [1, 2, 3, 4]);
        $waiting = $this->reversed($first);
        $this->close('2026-06-10', 1);

        // One recorded before the closing would still change a closed day.
        $this->assertInvalid('transaction_date', fn () => $this->postDraft($waiting));
        $this->act(TransactionService::class, 'cancel', $this->admin, $waiting);
        $posted = $this->postDraft($this->reversed($first));
        $this->assertSame(['2026-06-11', '2026-06-10'], [$posted->transaction_date->toDateString(), $this->fresh($first)->transaction_date->toDateString()]);

        $this->assertInvalid('transaction_date', fn () => $this->reversed($second, 'refund', ['transaction_date' => '2026-06-10']));
        $this->postDraft($this->reversed($second, 'refund', ['transaction_date' => '2026-06-14']));

        // Today is never closed, so a correction is always possible.
        $this->close('2026-06-14');
        $this->assertSame('2026-06-15', $this->postDraft($this->reversed($third))->transaction_date->toDateString());

        // Opened again, a correction has the original's date.
        $this->reopen('2026-06-09');
        $this->assertSame('2026-06-10', $this->postDraft($this->reversed($fourth))->transaction_date->toDateString());
        $this->assertSame(0, $this->balance($box));
    }

    public function test_an_opening_balance_in_closed_books_is_replaced_only_after_opening_them(): void
    {
        $this->setUpFinance();
        $box = $this->account();
        $wrong = $this->postDraft($this->opening($box, 100));
        $this->postDraft($this->recorded('expense', $box, 60));
        $right = $this->opening($box, 1000);
        $this->close('2026-06-12', 1);
        $together = fn ($reversal) => $this->act(TransactionService::class, 'post', $this->poster, $right, ['version' => 1, 'with_reversal_id' => $reversal->id]);
        $reversal = $this->reversed($wrong);
        $this->assertInvalid('transaction_date', fn () => $together($reversal));
        $this->act(TransactionService::class, 'cancel', $this->admin, $reversal);

        $this->reopen('1999-12-31');
        $together($this->reversed($wrong));
        $this->assertSame(94000, $this->balance($box));
    }

    public function test_only_past_days_are_closed_and_each_only_once(): void
    {
        foreach (['2026-06-15', '2026-06-16', 'x', null] as $through) {
            $this->assertInvalid('closed_through', fn () => $this->close($through));
        }
        $this->assertInvalid('closed_through', fn () => $this->reopen(null));

        $this->close('2026-05-31');
        foreach (['2026-05-31', '2026-05-30'] as $through) {
            $this->assertInvalid('closed_through', fn () => $this->close($through));
        }
        foreach (['2026-05-31', '2026-06-01', 'x'] as $through) {
            $this->assertInvalid('closed_through', fn () => $this->reopen($through));
        }
        $this->assertInvalid('reason', fn () => $this->reopen('2026-04-30', ' '));
        $this->assertInvalid('closed_through', fn () => $this->act(ClosingService::class, 'reopen', $this->admin, ['reason' => 'x']));

        $this->reopen('2026-04-30', 'Forgotten receipt');
        $this->close('2026-06-14');
        $this->assertSame([[3, '2026-06-14', null], [2, '2026-04-30', 'Forgotten receipt'], [1, '2026-05-31', null]], $this->act(ClosingService::class, 'history', $this->admin)
            ->map(fn (FinancialClosing $closing) => [$closing->number, $closing->closed_through->toDateString(), $closing->reason])->all());
        $this->assertSame(['financial_closing.closed', 'financial_closing.reopened', 'financial_closing.closed'], array_slice($this->loggedEvents(), -3));
        $this->assertStringNotContainsString('Forgotten', json_encode($this->securityLog->getRecords()));
    }

    /** The organization's day has begun although it is still yesterday in UTC. */
    public function test_days_end_in_the_organizations_time_zone(): void
    {
        $this->travelTo('2026-06-15 22:30:00');
        $this->assertSame('2026-06-15', $this->close('2026-06-15')->closed_through->toDateString());
    }

    public function test_nobody_closes_without_knowing_of_drafts(): void
    {
        $box = $this->account();
        $draft = $this->recorded('income', $box, 5);
        $this->recorded('income', $box, 5, ['transaction_date' => '2026-06-13']);
        $this->assertInvalid('pending_drafts', fn () => $this->close('2026-06-12'));
        $this->assertInvalid('pending_drafts', fn () => $this->close('2026-06-12', 2));
        $this->close('2026-06-12', 1);
        $this->act(TransactionService::class, 'cancel', $this->admin, $draft);
        $this->close('2026-06-13', 1);
    }

    public function test_nobody_closes_without_knowing_of_accounts_below_zero(): void
    {
        $this->setUpFinance();
        [$box, $wallet, $bank, $late] = [$this->account(), $this->account('WALLET', ['type' => 'e_wallet']), $this->account('BANK', ['type' => 'bank', 'allows_overdraft' => true]), $this->account('LATE')];
        $post = fn (string $type, $account, int $amount, string $date, array $more = []) => $this->postDraft($this->recorded($type, $account, $amount, ['transaction_date' => $date, ...$more]));
        // Enough now, but not on the day of the expense. Money that came and went on one day is no mistake.
        foreach ([$box, $wallet] as $account) {
            $post('income', $account, 100, '2026-06-12', $account === $wallet ? ['method' => 'e_wallet'] : []);
        }
        $post('expense', $box, 100, '2026-06-10');
        $post('expense', $wallet, 100, '2026-06-12', ['method' => 'e_wallet']);
        $post('expense', $bank, 100, '2026-06-10', ['method' => 'bank_transfer']);
        $post('income', $late, 100, '2026-06-14');
        $post('expense', $late, 100, '2026-06-13');

        $refused = function (string $through, ?int $known, string $message) {
            try {
                $this->close($through, null, null, $known);
                $this->fail('Closed.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString($message, $e->errors()['negative_accounts'][0]);
            }
        };
        $refused('2026-06-09', 1, 'No account was below zero');
        $this->close('2026-06-09');
        $refused('2026-06-10', null, '1 (BOX on 2026-06-10)');
        $refused('2026-06-13', 1, '2 (BOX on 2026-06-10, LATE on 2026-06-13)');
        $this->close('2026-06-10', null, null, 1);
        // It is still below zero on the next day, although nothing was posted then.
        $refused('2026-06-11', null, '1 (BOX on 2026-06-11)');
        $this->close('2026-06-11', null, null, 1);
        $this->close('2026-06-12');
        $this->reopen('2026-06-09');
        $refused('2026-06-12', null, '1 (BOX on 2026-06-10)');
    }

    public function test_closing_needs_its_permission_and_organization_wide_access(): void
    {
        $local = $this->createUser($this->tenantA, 'local@a.test', ['financial_periods.close'], ['A1', 'A2']);
        $closer = $this->createUser($this->tenantA, 'closer@a.test', ['financial_periods.close'], [], ['organization_wide_access' => true]);
        $director = $this->createUser($this->tenantA, 'director@a.test', ['financial_transactions.post'], [], ['organization_wide_access' => true]);

        foreach ([$local, $director] as $user) {
            $this->send($user, 'GET', '/financial-closings')->assertForbidden();
            $this->send($user, 'POST', '/financial-closings', ['closed_through' => '2026-05-31'])->assertForbidden();
            $this->send($user, 'POST', '/financial-closings/reopen', ['closed_through' => null, 'reason' => 'x'])->assertForbidden();
        }
        $this->send($closer, 'POST', '/financial-closings', ['closed_through' => '2026-05-31', 'number' => 9])->assertCreated()
            ->assertJson(['number' => 1, 'closed_through' => '2026-05-31', 'closed_by_user_id' => $closer->id]);
        $this->send($closer, 'POST', '/financial-closings/reopen', ['closed_through' => null, 'reason' => 'x'])->assertCreated()->assertJson(['number' => 2, 'closed_through' => null]);
        $this->send($closer, 'GET', '/financial-closings')->assertOk()->assertJsonCount(2)->assertJsonPath('0.number', 2);
    }

    private function close(?string $through, ?int $drafts = null, ?User $actor = null, ?int $negative = null): FinancialClosing
    {
        return $this->act(ClosingService::class, 'close', $actor ?? $this->admin, ['closed_through' => $through, 'pending_drafts' => $drafts, 'negative_accounts' => $negative]);
    }

    private function reopen(?string $through, string $reason = 'Invented'): FinancialClosing
    {
        return $this->act(ClosingService::class, 'reopen', $this->admin, ['closed_through' => $through, 'reason' => $reason]);
    }
}
