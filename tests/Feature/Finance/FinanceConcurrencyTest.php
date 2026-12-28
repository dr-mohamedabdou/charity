<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Models\FinancialAccount;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    public function test_books_do_not_close_during_a_posting_nor_a_posting_during_a_closing(): void
    {
        $box = $this->account();
        [$first, $second, $third] = array_map(fn () => $this->draft(null, $box, 5), [1, 2, 3]);
        $post = "update financial_transactions set status = 'posted', transaction_number = $1, posted_at = now(), posted_by_user_id = $2 where id = $3";

        // The closing waits for a posting that has begun, and then counts what is left.
        $posting = $this->connect();
        pg_query_params($posting, $post, [1, $this->poster->id, $first]);
        $closing = $this->startProcess('close-books', '2026-06-12', '2');
        $this->waitUntilBlocked(1);
        pg_query($posting, 'commit');
        $this->assertSame('done', $this->outcome($closing));

        // A posting waits for a closing that has begun, and is then refused, also without the application.
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_closings')->insert(['tenant_id' => $this->tenantA->id, 'closed_through' => '1999-12-31', 'reason' => 'x', 'closed_by_user_id' => $this->admin->id]));
        [$closing, $posting] = [$this->connect(), $this->connect()];
        pg_query_params($closing, "insert into financial_closings (tenant_id, closed_through, closed_by_user_id) values ($1, '2026-06-12', $2)", [$this->tenantA->id, $this->admin->id]);
        pg_send_query_params($posting, $post, [2, $this->poster->id, $second]);
        $this->admin = $this->poster;
        $process = $this->startProcess('post-transaction', $third, '1');
        $this->waitUntilBlocked(2);
        pg_query($closing, 'commit');
        $this->assertSame('23514', pg_result_error_field(pg_get_result($posting), PGSQL_DIAG_SQLSTATE));
        pg_close($posting);
        $this->assertSame('refused', $this->outcome($process));
        $this->assertSame(500, $this->balance($box));
    }

    public function test_two_people_cannot_both_close_the_same_days(): void
    {
        $gate = $this->connect();
        pg_query_params($gate, 'select pg_advisory_xact_lock(hashtextextended($1, 0))', ["financial_closing:{$this->tenantA->id}"]);
        $processes = [$this->startProcess('close-books', '2026-06-12', '0'), $this->startProcess('close-books', '2026-06-12', '0')];
        $this->waitUntilBlocked(2);
        pg_query($gate, 'commit');
        $outcomes = array_map($this->outcome(...), $processes);
        sort($outcomes);
        $this->assertSame(['done', 'refused'], $outcomes);
    }

    public function test_a_draft_is_posted_once(): void
    {
        $box = $this->account();
        $draft = $this->draft(null, $box, 5);
        $this->admin = $this->poster;
        $this->assertSame(['done', 'refused'], $this->together($box, fn () => [$this->startProcess('post-transaction', $draft, '1'), $this->startProcess('post-transaction', $draft, '1')]));
        $this->assertSame(500, $this->balance($box));
    }

    public function test_a_submission_sent_twice_is_saved_once(): void
    {
        $box = $this->account();
        $entry = json_encode($this->entry('income', $box, 5));
        $this->assertSame(['done', 'refused'], $this->together($box, fn () => [$this->startProcess('record-income', $entry, ''), $this->startProcess('record-income', $entry, '')]));
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame(1, DB::table('financial_transactions')->count()));
    }

    public function test_a_transaction_is_reversed_once(): void
    {
        $box = $this->account();
        $income = $this->draft(null, $box, 5);
        $this->postDirectly($income);
        $this->assertSame(['done', 'refused'], $this->together($box, fn () => array_map(fn () => $this->startProcess('reverse-transaction', $income, (string) Str::uuid()), [1, 2])));

        // PostgreSQL alone refuses the second as well.
        $other = $this->draft(null, $box, 5);
        $this->postDirectly($other);
        $sql = "insert into financial_transactions (tenant_id, type, transaction_date, amount, currency, source_account_id, category_id, branch_id, client_reference, recorded_by_user_id, reverses_transaction_id, reversal_kind, reversal_reason)
            select tenant_id, type, transaction_date, amount, currency, destination_account_id, category_id, branch_id, gen_random_uuid(), recorded_by_user_id, id, 'correction', 'x' from financial_transactions where id = $1";
        [$first, $second] = [$this->connect(), $this->connect()];
        pg_query_params($first, $sql, [$other]);
        pg_send_query_params($second, $sql, [$other]);
        $this->waitUntilBlocked(1);
        pg_query($first, 'commit');
        $this->assertSame('23505', pg_result_error_field(pg_get_result($second), PGSQL_DIAG_SQLSTATE));
        pg_close($second);
    }

    public function test_money_is_not_spent_while_its_receipt_is_reversed(): void
    {
        $box = $this->account();
        $income = $this->recorded('income', $box, 100, ['transaction_date' => '2026-06-01']);
        $this->postDirectly($income->id);
        $drafts = [$this->reversed($income)->id, $this->payment($box, 60)];
        $this->admin = $this->poster;
        $this->assertSame(['done', 'refused'], $this->together($box, fn () => array_map(fn ($id) => $this->startProcess('post-transaction', $id, '1'), $drafts)));
        $this->assertContains($this->balance($box), [0, 4000]);
    }

    public function test_many_postings_at_once_keep_every_balance_and_number(): void
    {
        $accounts = [$this->account('ONE'), $this->account('TWO')];
        foreach ($accounts as $account) {
            $this->post100($account);
        }
        $drafts = [];
        foreach (range(1, 4) as $i) {
            array_push($drafts, $this->draft($accounts[0], $accounts[1], 10 * $i), $this->draft($accounts[1], $accounts[0], 7 * $i));
        }
        $this->admin = $this->poster;
        $this->assertSame(array_fill(0, 8, 'done'), $this->together($accounts[0], fn () => array_map(fn ($id) => $this->startProcess('post-transaction', $id, '1'), $drafts)));
        $this->assertSame([10000 - 10000 + 7000, 10000 + 10000 - 7000], array_map($this->balance(...), $accounts));
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame(range(1, 10), DB::table('financial_transactions')->orderBy('transaction_number')->pluck('transaction_number')->all()));
    }

    /** One corrects an opening balance, and the other posts only the reversal of the wrong one. */
    public function test_a_corrected_opening_balance_and_its_reversal_at_once(): void
    {
        $box = $this->account();
        $wrong = $this->postDraft($this->opening($box, 100));
        [$right, $reversal] = [$this->opening($box, 150), $this->reversed($wrong)];
        $this->admin = $this->poster;
        // Has the reversal, and next wants the account.
        $other = $this->connect();
        pg_query_params($other, 'select 1 from financial_transactions where id = $1 for update', [$reversal->id]);
        $process = $this->startProcess('post-with-reversal', $right->id, $reversal->id);
        $this->waitUntilBlocked(1);
        $this->assertNotFalse(pg_query_params($other, 'select 1 from financial_accounts where id = $1 for update', [$box->id]), pg_last_error($other));
        pg_query($other, 'commit');
        $this->assertSame('done', $this->outcome($process));
        $this->assertSame(15000, $this->balance($box));
    }

    private function post100(FinancialAccount $account): void
    {
        $this->postDraft($this->opening($account, 100));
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

    /** Two postings already wait for each other at the number. This shows that the account is locked as well. */
    public function test_postgresql_alone_waits_for_an_account_that_is_in_use(): void
    {
        $box = $this->account();
        $this->postDraft($this->opening($box, 900));
        $id = $this->payment($box, 600);
        [$first, $second] = [$this->connect(), $this->connect()];
        pg_query_params($first, 'select 1 from financial_accounts where id = $1 for update', [$box->id]);
        pg_send_query_params($second, "update financial_transactions set status = 'posted', posted_at = now(), posted_by_user_id = $1 where id = $2", [$this->poster->id, $id]);
        $this->waitUntilBlocked(1);
        pg_query($first, 'commit');
        $this->assertSame(1, pg_affected_rows(pg_get_result($second)));
        pg_query($second, 'commit');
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
