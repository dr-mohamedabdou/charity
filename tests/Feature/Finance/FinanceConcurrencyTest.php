<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Models\FinancialAccount;
use Closure;
use Illuminate\Support\Facades\DB;
use Tests\Feature\RunsConcurrently;

/** Truly simultaneous work, each in its own PHP process or database session. */
class FinanceConcurrencyTest extends FinanceTestCase
{
    use RunsConcurrently;

    protected function setUp(): void
    {
        parent::setUp();
        // The other processes use the real date, and post as "the administrator".
        $this->travelBack();
    }

    public function test_two_payments_cannot_spend_the_same_money(): void
    {
        $box = $this->account();
        $this->postDraft($this->opening($box, 900));
        $drafts = [$this->payment($box, 600), $this->payment($box, 600)];
        $this->admin = $this->poster;
        $outcomes = $this->together($box, fn () => array_map(fn ($id) => $this->startProcess('post-transaction', $id, '1'), $drafts));
        $this->assertSame(['done', 'refused'], $outcomes);
        $this->assertSame(30000, $this->balance($box));
    }

    public function test_an_account_gets_one_opening_balance_and_numbers_do_not_repeat(): void
    {
        [$box, $other] = [$this->account(), $this->account('BOX2')];
        $drafts = [$this->opening($box, 1)->id, $this->opening($box, 2)->id];
        $recorder = $this->admin;
        $this->admin = $this->poster;
        $this->assertSame(['done', 'refused'], $this->together($box, fn () => array_map(fn ($id) => $this->startProcess('post-transaction', $id, '1'), $drafts)));

        // Different accounts wait for each other only for the number.
        $drafts = [$this->draft(null, $box, 5, ['recorded_by_user_id' => $recorder->id]), $this->draft(null, $other, 5, ['recorded_by_user_id' => $recorder->id])];
        $holder = $this->connect();
        pg_query_params($holder, 'select pg_advisory_xact_lock(hashtextextended($1, 0))', ["financial_transaction_number:{$this->tenantA->id}"]);
        $processes = array_map(fn ($id) => $this->startProcess('post-transaction', $id, '1'), $drafts);
        $this->waitUntilBlocked(2);
        pg_query($holder, 'commit');
        $this->assertSame(['done', 'done'], array_map($this->outcome(...), $processes));
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame([1, 2, 3], DB::table('financial_transactions')->whereNotNull('transaction_number')->orderBy('transaction_number')->pluck('transaction_number')->all()));
    }

    public function test_opposite_transfers_do_not_block_each_other(): void
    {
        [$one, $two] = [$this->account('ONE'), $this->account('TWO')];
        $this->postDraft($this->opening($one, 100));
        $this->postDraft($this->opening($two, 100));
        $drafts = [$this->draft($one, $two, 10), $this->draft($two, $one, 30)];
        $this->admin = $this->poster;
        $this->assertSame(['done', 'done'], $this->together($one, fn () => array_map(fn ($id) => $this->startProcess('post-transaction', $id, '1'), $drafts)));
        $this->assertSame([12000, 8000], [$this->balance($one), $this->balance($two)]);
    }

    public function test_an_account_does_not_end_while_money_arrives(): void
    {
        $box = $this->account();
        $id = $this->incomeFor($box);
        $posting = $this->connect();
        pg_query_params($posting, "update financial_transactions set status = 'posted', transaction_number = 1, posted_at = now(), posted_by_user_id = $1 where id = $2", [$this->poster->id, $id]);
        $process = $this->startProcess('end-account', $box->id, 'x');
        $this->waitUntilBlocked(1);
        pg_query($posting, 'commit');
        $this->assertSame('refused', $this->outcome($process));
        $this->assertTrue($this->fresh($box)->is_active);
    }

    /** Plain queries, which take none of the application's locks. */
    public function test_postgresql_alone_keeps_an_account_above_zero(): void
    {
        $box = $this->account();
        $this->postDraft($this->opening($box, 900));
        $sql = "update financial_transactions set status = 'posted', transaction_number = $1, posted_at = now(), posted_by_user_id = $2 where id = $3";
        $ids = [$this->payment($box, 600), $this->payment($box, 600)];
        [$first, $second] = [$this->connect(), $this->connect()];
        pg_query_params($first, $sql, [50, $this->poster->id, $ids[0]]);
        pg_send_query_params($second, $sql, [51, $this->poster->id, $ids[1]]);
        $this->waitUntilBlocked(1);
        pg_query($first, 'commit');
        $this->assertSame('23514', pg_result_error_field(pg_get_result($second), PGSQL_DIAG_SQLSTATE));
        pg_close($second);
        $this->assertSame(30000, $this->balance($box));
    }

    private function payment(FinancialAccount $account, int $amount): string
    {
        return $this->draft($account, null, $amount, ['recorded_by_user_id' => $this->createUser($this->tenantA, uniqid().'@a.test')->id]);
    }

    private function incomeFor(FinancialAccount $account): string
    {
        return $this->draft(null, $account, 5);
    }

    /** The processes wait at the account, and then go on together. */
    private function together(FinancialAccount $account, Closure $start): array
    {
        $gate = $this->connect();
        pg_query_params($gate, 'select 1 from financial_accounts where id = $1 for update', [$account->id]);
        $processes = $start();
        $this->waitUntilBlocked(count($processes));
        pg_query($gate, 'commit');
        pg_close($gate);
        $outcomes = array_map($this->outcome(...), $processes);
        sort($outcomes);

        return $outcomes;
    }
}
