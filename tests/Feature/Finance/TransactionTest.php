<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\TransactionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TransactionTest extends FinanceTestCase
{
    public function test_only_what_is_posted_counts(): void
    {
        $account = $this->account();
        $draft = $this->opening($account, '1250.50');
        $this->assertSame([0, 'draft', null], [$this->balance($account), $draft->status->value, $draft->transaction_number]);

        $posted = $this->postDraft($draft);
        $this->assertSame([125050, 'posted', 1, $this->poster->id], [$this->balance($account), $posted->status->value, $posted->transaction_number, $posted->posted_by_user_id]);
        $this->assertInvalid('status', fn () => $this->postDraft($draft, version: 1));

        $other = $this->account('BOX2');
        $cancelled = $this->opening($other);
        $this->act(TransactionService::class, 'cancel', $this->poster, $cancelled);
        $this->assertInvalid('status', fn () => $this->postDraft($cancelled, version: 1));
        $this->assertSame(0, $this->balance($other));
        // Numbers follow each other although a draft was cancelled in between.
        $this->assertSame(2, $this->postDraft($this->opening($other))->transaction_number);
    }

    public function test_nobody_posts_what_they_recorded(): void
    {
        $account = $this->account();
        $transaction = $this->opening($account);
        // Not even someone with every permission.
        $this->assertForbidden(fn () => $this->postDraft($transaction, $this->admin));
        $this->assertSqlState('23514', fn () => $this->postDirectly($transaction->id, $this->admin));

        // Nor can the poster change it first.
        $this->assertForbidden(fn () => $this->act(TransactionService::class, 'update', $this->poster, $transaction, ['amount' => 5, 'transaction_date' => '2026-06-01']));
        $manager = $this->createAdministrator($this->tenantA, 'second@a.test');
        $this->assertForbidden(fn () => $this->act(TransactionService::class, 'update', $manager, $transaction, ['amount' => 5, 'transaction_date' => '2026-06-01']));
        $this->assertSame('posted', $this->postDraft($transaction, $manager)->status->value);
    }

    public function test_nobody_posts_what_they_have_not_seen(): void
    {
        $transaction = $this->opening($this->account(), 100);
        $edit = fn ($amount) => $this->act(TransactionService::class, 'update', $this->admin, $transaction, ['amount' => $amount, 'transaction_date' => '2026-06-01']);
        $this->assertSame(2, $edit(900)->version);
        $this->assertSame(2, $edit(900)->version);
        $this->assertInvalid('version', fn () => $this->postDraft($transaction, version: 1));
        $this->assertSame('900.00', $this->postDraft($transaction, version: 2)->amount);
        $this->assertInvalid('status', fn () => $edit(5));
    }

    public function test_opening_balances_come_first_and_once(): void
    {
        $account = $this->account();
        foreach (['amount' => 0, 'transaction_date' => '2026-06-16', 'is_overdrawn' => true, 'client_reference' => 'x'] as $field => $value) {
            $this->assertInvalid($field, fn () => $this->opening($account, attributes: [$field => $value]));
        }

        $this->postDirectly($this->draft(null, $account, 5, ['transaction_date' => '2026-05-31']));
        $late = $this->opening($account);
        $this->assertInvalid('transaction_date', fn () => $this->postDraft($late));
        $this->assertSqlState('23514', fn () => $this->postDirectly($late->id));

        $other = $this->account('BOX2');
        $second = $this->opening($other);
        $this->postDraft($this->opening($other));
        $this->assertInvalid('type', fn () => $this->postDraft($second));
        $this->assertSqlState('23514', fn () => $this->postDirectly($second->id));
        $early = $this->draft(null, $other, 5, ['transaction_date' => '2026-05-31']);
        $this->assertSqlState('23514', fn () => $this->postDirectly($early));

        $reference = (string) Str::uuid();
        $this->opening($this->account('BOX3'), attributes: ['client_reference' => $reference]);
        $this->assertInvalid('client_reference', fn () => $this->opening($this->account('BOX4'), attributes: ['client_reference' => $reference]));
    }

    public function test_only_a_bank_account_that_allows_it_goes_below_zero(): void
    {
        $bank = $this->account('BANK', ['type' => 'bank', 'allows_overdraft' => true]);
        $this->postDraft($this->opening($bank, 300, ['is_overdrawn' => true]));
        $this->assertSame(-30000, $this->balance($bank));
        $this->assertInvalid('allows_overdraft', fn () => $this->act(AccountService::class, 'update', $this->admin, $bank, ['allows_overdraft' => false]));
        $this->postDirectly($this->draft($bank, null, 1));

        $box = $this->account();
        $this->postDraft($this->opening($box, 100));
        $this->assertSqlState('23514', fn () => $this->postDirectly($this->draft($box, null, '100.01')));
        $this->postDirectly($this->draft($box, null, 100));
        $this->assertSame(0, $this->balance($box));
    }

    public function test_balances_agree_with_a_separate_calculation(): void
    {
        mt_srand(6);
        $accounts = [$this->account('A'), $this->account('B'), $this->account('C', ['type' => 'bank', 'allows_overdraft' => true])];
        $expected = [0, 0, 0];

        for ($i = 0; $i < 60; $i++) {
            $amount = mt_rand(1, 90000);
            $from = mt_rand(-1, 2);
            $to = $from === -1 ? mt_rand(0, 2) : mt_rand(-1, 2);
            if ($from === $to) {
                continue;
            }
            $draft = $this->draft($accounts[$from] ?? null, $accounts[$to] ?? null, $amount / 100);
            if (in_array($from, [0, 1], true) && $expected[$from] < $amount) {
                $this->assertSqlState('23514', fn () => $this->postDirectly($draft));

                continue;
            }
            $this->postDirectly($draft);
            $expected[$from] = isset($expected[$from]) ? $expected[$from] - $amount : null;
            $expected[$to] = isset($expected[$to]) ? $expected[$to] + $amount : null;
            unset($expected[-1]);
        }

        $this->assertSame($expected, array_map($this->balance(...), $accounts));
        // What one side of a transfer loses, the other gains.
        $this->withDatabaseTenant($this->tenantA, function () {
            $this->assertGreaterThan(5, DB::table('financial_movements')->where('type', 'transfer')->count());
            $this->assertSame('0.00', DB::table('financial_movements')->where('type', 'transfer')->sum('change'));
        });
    }
}
