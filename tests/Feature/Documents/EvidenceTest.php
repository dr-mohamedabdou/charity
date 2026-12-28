<?php

namespace Tests\Feature\Documents;

use App\Domain\Documents\DocumentStore;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\ClosingService;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Finance\FinanceTestCase;
use Tests\Feature\RunsConcurrently;

/** Accepting documents, the rules that ask for them, and posting. The cashier records and uploads; the manager decides and posts. */
class EvidenceTest extends FinanceTestCase
{
    use InventedFiles, RunsConcurrently;

    private const CHECK = '23514';

    private const VIEW = ['financial_transactions.view', 'financial_documents.view'];

    private const DECIDE = [...self::VIEW, 'financial_documents.view_sensitive', 'financial_documents.accept'];

    private const TABLES = ['financial_document_decisions', 'financial_document_rules', 'financial_evidence_checks'];

    private FinancialAccount $box;

    private User $cashier;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        // Scans and decisions are dated by PostgreSQL.
        $this->travelBack();
        Storage::fake(DocumentStore::DISK);
        config(['documents.key' => 'test:'.base64_encode(str_repeat('k', 32)), 'documents.max_disk_usage' => 100]);
        $this->box = $this->account('BOX');
        $this->cashier = $this->person('cashier', [...self::VIEW, 'financial_documents.upload', 'financial_transactions.record_income', 'financial_transactions.record_expense', 'financial_transactions.post', 'financial_transactions.reverse']);
        $this->manager = $this->person('manager', [...self::DECIDE, 'financial_documents.upload', 'financial_transactions.post']);
        $this->postDraft($this->recorded('income', $this->box, 10000), $this->admin);
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            pg_close($connection);
        }
        DB::disconnect('pgsql_scanner');

        parent::tearDown();
    }

    public function test_neither_an_upload_nor_a_scan_is_evidence_but_an_acceptance_is(): void
    {
        $this->rule('expense', 100, 'before_posting');
        $expense = $this->expense(100);
        $this->evidence($expense)->assertExactJson(['mode' => 'before_posting', 'was_met_at_posting' => null, 'has_evidence' => false]);
        $refused = function () use ($expense) {
            $this->posting($expense)->assertJsonValidationErrors('documents');
            // Also for direct SQL as the application's role.
            $this->assertSqlState(self::CHECK, fn () => $this->postDirectly($expense->id, $this->manager));
        };
        $refused();
        $id = $this->upload($expense);
        $refused();
        $this->accept($id)->assertJsonValidationErrors('document');
        $this->scan($id);
        $refused();
        $this->assertTrue($this->list($expense)[0]['can_accept']);

        $this->accept($id)->assertOk()->assertJson(['decision' => 'accepted', 'is_evidence' => true, 'decided_by_user_id' => $this->manager->id, 'can_accept' => false, 'is_same_file_used_elsewhere' => false]);
        $this->accept($id)->assertJsonValidationErrors('document');
        $this->assertContains('financial_document.accepted', $this->loggedEvents());
        $this->posting($expense)->assertOk()->assertJsonPath('status', 'posted');
        $this->evidence($expense)->assertExactJson(['mode' => 'before_posting', 'was_met_at_posting' => true, 'has_evidence' => true]);
        $this->assertSame('accepted', $this->send($this->manager, 'GET', "/financial-documents/{$id}/history")->json('data.0.event'));

        // Below the amount nothing is asked for.
        $small = $this->expense(99.99);
        $this->posting($small)->assertOk();
        $this->evidence($small)->assertExactJson(['mode' => 'none', 'was_met_at_posting' => null, 'has_evidence' => false]);
    }

    public function test_neither_the_uploader_nor_the_recorder_decides_and_all_permissions_are_needed(): void
    {
        $expense = $this->expense();
        $id = $this->clean($expense);
        $own = $this->clean($expense, $this->manager);
        $both = $this->person('both', [...self::DECIDE, 'financial_transactions.record_expense']);
        $recorded = $this->recorded('expense', $this->box, 5, [], $both);
        $others = $this->clean($recorded, $this->admin);

        // By the uploader, and by whoever recorded it.
        foreach ([[$own, $this->manager], [$others, $both]] as [$document, $user]) {
            $this->accept($document, $user)->assertForbidden();
            $this->reject($document, $user)->assertForbidden();
            foreach (['accepted', 'rejected'] as $decision) {
                $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($document, $decision, $user));
            }
        }
        $this->assertFalse($this->list($recorded, $both)[0]['can_accept']);
        $this->assertArrayNotHasKey('is_same_file_used_elsewhere', $this->list($recorded, $both)[0]);

        foreach (self::DECIDE as $i => $missing) {
            $user = $this->person("without{$i}", array_values(array_diff(self::DECIDE, [$missing])));
            $this->accept($id, $user)->assertForbidden();
            $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($id, 'accepted', $user));
        }
        $stranger = $this->createUser($this->tenantA, 'stranger@a.test', self::DECIDE, ['A1']);
        $elsewhere = $this->createUser($this->tenantA, 'elsewhere@a.test', [...self::DECIDE, 'financial_accounts.oversee'], ['A2']);
        foreach ([$stranger, $elsewhere] as $user) {
            $this->accept($id, $user)->assertForbidden();
            $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($id, 'accepted', $user));
        }

        // Nor someone who no longer has the account.
        $former = $this->person('former', self::DECIDE);
        $this->prepare($this->tenantA, fn () => DB::table('financial_account_assignments')->where('user_id', $former->id)->update(['ended_at' => now(), 'ended_by_user_id' => $this->admin->id]));
        $this->accept($id, $former)->assertForbidden();
        $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($id, 'accepted', $former));

        // An ordinary document needs no right to see sensitive ones.
        $ordinary = $this->person('ordinary', [...self::VIEW, 'financial_documents.accept']);
        $this->send($this->manager, 'POST', "/financial-documents/{$id}/sensitivity", ['is_sensitive' => false])->assertOk();
        $this->accept($id, $ordinary)->assertOk();
        $overseer = $this->createUser($this->tenantA, 'overseer@a.test', [...self::DECIDE, 'financial_accounts.oversee'], ['A1']);
        $this->reject($id, $overseer)->assertOk();
    }

    public function test_a_changed_draft_needs_a_new_acceptance(): void
    {
        $this->rule('expense', 0, 'before_posting');
        $expense = $this->expense(5);
        $id = $this->clean($expense);
        $this->accept($id)->assertOk();
        $this->act(TransactionService::class, 'update', $this->cashier, $expense, $this->entry('expense', $this->box, 5000));
        $this->assertFalse($this->list($expense)[0]['is_evidence']);
        $this->posting($expense)->assertJsonValidationErrors('documents');
        // For the version that the person has seen.
        $this->accept($id, version: 1)->assertJsonValidationErrors('version');
        $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($id, 'accepted', $this->manager, ['transaction_version' => 1]));
        $this->accept($id, version: 2)->assertOk();

        // A change cannot hide behind the old version.
        foreach ([['amount' => 9000], ['description' => 'x'], ['amount' => 5, 'version' => 1]] as $change) {
            $this->assertSqlState(self::CHECK, fn () => $this->inA(fn () => DB::table('financial_transactions')->where('id', $expense->id)->update($change)));
        }
        $this->posting($expense)->assertOk();
    }

    public function test_rejecting_and_withdrawing(): void
    {
        $this->rule('expense', 0, 'follow_up');
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->withdraw($id)->assertJsonValidationErrors('document');
        $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($id, 'withdrawn'));
        $this->send($this->manager, 'POST', "/financial-documents/{$id}/reject", ['reason' => ' '])->assertJsonValidationErrors('reason');
        $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($id, 'rejected', values: ['reason' => ' ']));
        $this->reject($id)->assertOk()->assertJson(['decision' => 'rejected', 'reason' => 'Invented reason', 'is_evidence' => false]);
        $this->reject($id)->assertJsonValidationErrors('document');
        $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($id, 'rejected'));
        // The reason can describe a sensitive content.
        $this->assertArrayNotHasKey('reason', $this->list($expense, $this->cashier)[0]);

        // A second look is possible, and the latest decision counts.
        $this->accept($id)->assertOk();
        $this->reject($id)->assertOk()->assertJsonPath('is_evidence', false);
        $this->accept($id)->assertOk();
        foreach (['accepted', 'withdrawn'] as $wrong) {
            $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($id, $wrong));
        }
        $this->posting($expense)->assertOk();
        $this->assertSame([], $this->missing());
        $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($this->clean($expense), 'withdrawn'));

        $this->reject($id)->assertJsonValidationErrors('document');
        $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($id, 'rejected'));
        $before = $this->inA(fn () => (array) DB::table('financial_transactions')->find($expense->id));
        $this->withdraw($id)->assertOk()->assertJson(['decision' => 'withdrawn', 'is_evidence' => false, 'can_accept' => false]);
        $this->assertSame($before, $this->inA(fn () => (array) DB::table('financial_transactions')->find($expense->id)));
        $this->assertSame([$expense->id], array_column($this->missing(), 'id'));
        $this->evidence($expense)->assertExactJson(['mode' => 'follow_up', 'was_met_at_posting' => true, 'has_evidence' => false]);
        foreach (['accept', 'reject', 'withdraw'] as $step) {
            $this->{$step}($id)->assertJsonValidationErrors('document');
        }
        $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($id, 'accepted'));

        // Another one takes its place.
        $new = $this->clean($expense);
        $this->accept($new)->assertOk();
        $this->assertSame([], $this->missing());
        $this->assertSame(['withdrawn', 'accepted', 'rejected', 'accepted', 'rejected'], array_values(array_intersect(
            array_column($this->send($this->manager, 'GET', "/financial-documents/{$id}/history")->json('data'), 'event'), ['withdrawn', 'accepted', 'rejected'])));
    }

    public function test_evidence_found_infected_later_no_longer_counts(): void
    {
        $this->rule('expense', 0, 'before_posting');
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->accept($id)->assertOk();
        $this->scan($id, 'infected');
        $this->assertSame(['accepted', false], [$this->list($expense)[0]['decision'], $this->list($expense)[0]['is_evidence']]);
        $this->posting($expense)->assertJsonValidationErrors('documents');
        $this->accept($id)->assertJsonValidationErrors('document');
        $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($id, 'accepted'));
    }

    public function test_no_document_of_a_cancelled_draft_is_decided_on(): void
    {
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->act(TransactionService::class, 'cancel', $this->cashier, $expense);
        $this->accept($id)->assertJsonValidationErrors('status');
        $this->assertFalse($this->list($expense)[0]['can_accept']);
        $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($id, 'accepted'));
    }

    public function test_the_rule_with_the_highest_amount_that_is_reached_applies_and_the_latest_of_those(): void
    {
        $mode = fn (string|int|float $amount, string $type = 'expense') => $this->evidence($this->recorded($type, $this->box, $amount, [], $this->cashier))->json('mode');
        $this->assertSame('none', $mode(5));
        $this->rule('expense', 0, 'follow_up');
        $this->rule('expense', 1000, 'before_posting');
        $this->rule('expense', 5000, 'none');
        $this->assertSame(['follow_up', 'follow_up', 'before_posting', 'before_posting', 'none', 'none'], array_map($mode, [0.01, 999.99, 1000, 4999.99, 5000, 6000]));
        $this->rule('expense', 1000, 'follow_up');
        $this->assertSame('follow_up', $mode(1000));
        $this->assertSame('none', $mode(1000, 'income'));
        $this->send($this->admin, 'POST', '/financial-document-rules', ['kind' => 'expense', 'amount_from' => 1000, 'mode' => 'follow_up'])->assertJsonValidationErrors('mode');

        $rules = $this->send($this->admin, 'GET', '/financial-document-rules')->assertOk()->json();
        $this->assertSame([[4, '1000.00', 'follow_up', true], [3, '5000.00', 'none', true], [2, '1000.00', 'before_posting', false], [1, '0.00', 'follow_up', true]],
            array_map(fn ($rule) => [$rule['number'], $rule['amount_from'], $rule['mode'], $rule['is_current']], $rules));

        foreach ([['kind' => 'correction'], ['kind' => ['expense']], ['mode' => 'later'], ['amount_from' => -1], ['amount_from' => null], ['kind' => 'refund', 'mode' => 'before_posting'], ['kind' => 'assistance', 'mode' => 'before_posting']] as $wrong) {
            $this->send($this->admin, 'POST', '/financial-document-rules', ['kind' => 'expense', 'amount_from' => 7, 'mode' => 'follow_up', ...$wrong])->assertUnprocessable();
        }
        foreach ([['refund', 'before_posting'], ['assistance', 'before_posting'], ['correction', 'follow_up'], ['expense', 'later']] as [$kind, $wrong]) {
            $this->assertSqlState(self::CHECK, fn () => $this->ruleDirectly(['kind' => $kind, 'mode' => $wrong]));
        }
        foreach ([-1, 'NaN'] as $wrong) {
            $this->assertSqlState(self::CHECK, fn () => $this->ruleDirectly(['amount_from' => $wrong]));
        }

        // For every branch, so only for people who reach all of them.
        $local = $this->person('local', ['financial_documents.manage_rules']);
        $this->send($local, 'GET', '/financial-document-rules')->assertForbidden();
        $this->send($local, 'POST', '/financial-document-rules', ['kind' => 'expense', 'amount_from' => 7, 'mode' => 'none'])->assertForbidden();
    }

    public function test_income_needs_someone_else_only_if_a_rule_asks_for_evidence_first(): void
    {
        $this->rule('income', 50, 'before_posting');
        $income = $this->recorded('income', $this->box, 50, [], $this->cashier);
        $id = $this->clean($income);
        $this->posting($income, $this->cashier)->assertJsonValidationErrors('documents');
        $this->accept($id)->assertOk();
        $this->posting($income, $this->cashier)->assertOk();
        $this->posting($this->recorded('income', $this->box, 49, [], $this->cashier), $this->cashier)->assertOk();
    }

    public function test_transfers_and_opening_balances_can_need_evidence_but_reversals_never_wait(): void
    {
        foreach (['income', 'expense', 'transfer', 'opening_balance'] as $kind) {
            $this->rule($kind, 0, 'follow_up');
        }
        $second = $this->account('SECOND');
        $opening = $this->opening($second);
        $this->postDraft($opening);
        $transfer = $this->act(TransactionService::class, 'recordTransfer', $this->admin, $this->transfer($this->box, $second, 10));
        $expense = $this->expense();
        foreach (['expense', 'transfer', 'opening_balance'] as $kind) {
            $this->rule($kind, 0, 'before_posting');
        }
        // The rule at the moment of posting counts, also for older drafts.
        foreach ([$transfer, $expense, $this->opening($this->account('THIRD'))] as $draft) {
            $this->posting($draft, $this->poster)->assertJsonValidationErrors('documents');
        }
        foreach ([$expense, $transfer] as $draft) {
            $this->accept($this->clean($draft))->assertOk();
            $this->posting($draft, $this->poster)->assertOk();
        }

        $this->rule('refund', 0, 'follow_up');
        $refund = $this->reversed($expense, 'refund', ['transaction_date' => '2026-06-11']);
        $correction = $this->reversed($transfer);
        foreach ([[$refund, 'follow_up'], [$correction, 'none']] as [$draft, $mode]) {
            $this->evidence($draft)->assertJsonPath('mode', $mode);
            $this->posting($draft, $this->poster)->assertOk();
        }
        // It is asked for until the mistake is corrected.
        $this->assertContains($opening->id, array_column($this->missing($this->admin), 'id'));
        // A wrong opening balance and the right one, posted together.
        $wrong = $this->reversed($opening);
        $this->assertContains($opening->id, array_column($this->missing($this->admin), 'id'));
        $right = $this->opening($second, 90);
        $together = fn () => $this->send($this->poster, 'POST', "/financial-transactions/{$right->id}/post", ['version' => 1, 'with_reversal_id' => $wrong->id]);
        $together()->assertJsonValidationErrors('documents');
        $this->accept($this->clean($right))->assertOk();
        $together()->assertOk();

        $this->assertSame([$refund->id], array_column($this->missing($this->admin), 'id'));
    }

    public function test_missing_evidence_is_listed_for_ones_accounts_only(): void
    {
        $old = $this->expense();
        $this->posting($old)->assertOk();
        $this->rule('expense', 0, 'follow_up');
        $first = $this->expense(7);
        $late = $this->expense(8, ['transaction_date' => '2026-06-12']);
        foreach ([$late, $first] as $expense) {
            $this->posting($expense)->assertOk();
        }
        $this->upload($first);
        // Posted before any rule: never asked for.
        $this->assertSame([$first->id, $late->id], array_column($this->missing(), 'id'));
        $this->assertSame(['transaction_number' => 3 + 1, 'type' => 'expense', 'reversal_kind' => null, 'transaction_date' => '2026-06-10', 'amount' => '7.00', 'currency' => 'EGP',
            'mode' => 'follow_up', 'days_since_posting' => 0, 'documents' => 1, 'is_reversed' => false], array_diff_key($this->missing()[0], ['id' => 1]));
        $this->travel(3)->days();
        $this->assertSame(3, $this->missing()[0]['days_since_posting']);
        $this->travelBack();

        $other = $this->account('OTHER');
        $stranger = $this->createUser($this->tenantA, 'stranger@a.test', self::VIEW, ['A1']);
        $this->assignTo($other, $stranger);
        $this->assertSame([], $this->missing($stranger));
        $this->assertSame([], $this->missing($this->createUser($this->tenantA, 'a2@a.test', [...self::VIEW, 'financial_accounts.oversee'], ['A2'])));
        $this->evidence($first, $stranger)->assertForbidden();

        // A later rule changes nothing for them, and asks nothing of the next.
        $this->rule('expense', 0, 'none');
        $this->posting($this->expense())->assertOk();
        $this->assertCount(2, $this->missing());
        $this->accept($this->clean($late))->assertOk();
        $this->assertSame([$first->id], array_column($this->missing(), 'id'));
    }

    public function test_closing_shows_what_is_missing_on_its_days_and_does_not_refuse(): void
    {
        $this->rule('expense', 0, 'follow_up');
        foreach (['2026-06-02', '2026-06-03', '2026-06-05', '2026-06-06'] as $day) {
            $this->posting($this->expense(5, ['transaction_date' => $day]))->assertOk();
        }
        $close = fn (string $day) => $this->send($this->admin, 'POST', '/financial-closings', ['closed_through' => $day, 'negative_accounts' => 1]);
        $close('2026-06-03')->assertCreated()->assertJson(['closed_through' => '2026-06-03', 'missing_evidence' => 2]);
        $close('2026-06-05')->assertCreated()->assertJsonPath('missing_evidence', 1);
        // It can still be added.
        $first = collect($this->missing())->firstWhere('transaction_date', '2026-06-02')['id'];
        $this->accept($this->clean($this->asTenant($this->tenantA, fn () => FinancialTransaction::find($first))))->assertOk();
        $this->assertCount(3, $this->missing());
        $this->act(ClosingService::class, 'reopen', $this->admin, ['closed_through' => '2026-06-01', 'reason' => 'x']);
        $close('2026-06-05')->assertCreated()->assertJsonPath('missing_evidence', 2);
    }

    public function test_the_same_file_used_twice_is_a_warning_for_whoever_decides(): void
    {
        [$first, $second] = [$this->expense(), $this->expense()];
        $id = $this->clean($first, contents: $this->pdf('same'));
        $again = $this->clean($first, contents: $this->pdf('same'));
        $warned = fn (FinancialTransaction $transaction) => $this->list($transaction)[0]['is_same_file_used_elsewhere'];
        // Twice for the same transaction is harmless.
        $this->assertFalse($warned($first));
        $this->clean($second, contents: $this->pdf('same'));
        $this->assertTrue($warned($first));
        $this->assertArrayNotHasKey('is_same_file_used_elsewhere', $this->list($first, $this->cashier)[0]);
        $this->accept($id)->assertOk()->assertJsonPath('is_same_file_used_elsewhere', true);
        $this->act(TransactionService::class, 'cancel', $this->cashier, $second);
        $this->assertFalse($warned($first));
        $this->accept($again)->assertOk();
    }

    public function test_useless_files_take_no_place_but_cannot_be_piled_up(): void
    {
        $expense = $this->expense();
        $ids = [];
        for ($i = 0; $i < 10; $i++) {
            $ids[] = $this->documentOf($expense);
        }
        $file = fn () => $this->send($this->cashier, 'POST', "/financial-transactions/{$expense->id}/documents", ['file' => UploadedFile::fake()->createWithContent('x.pdf', $this->pdf()), 'client_reference' => (string) Str::uuid()]);
        $file()->assertJsonValidationErrors('file');
        $this->assertSqlState(self::CHECK, fn () => $this->documentOf($expense));
        $this->scan($ids[0], 'infected');
        $this->scan($ids[1], 'unscannable');
        $this->scan($ids[2], 'failed');
        $file()->assertCreated();
        $file()->assertCreated();
        $file()->assertJsonValidationErrors('file');

        for ($count = 12; $count < 30; $count++) {
            $this->scan($ids[$count - 10], 'infected');
            $ids[] = $this->documentOf($expense);
            if ($count - 10 >= 9) {
                $this->scan(end($ids), 'infected');
            }
        }
        $file()->assertJsonValidationErrors('file')->assertJsonFragment(['message' => 'Too many files of this transaction could not be used. It takes no more.']);
        $this->assertSqlState(self::CHECK, fn () => $this->documentOf($expense));
    }

    public function test_an_edit_and_an_acceptance_at_once(): void
    {
        $expense = $this->expense();
        $id = $this->clean($expense);
        $other = $this->connect();
        pg_query_params($other, 'update financial_transactions set amount = 900, version = 2 where id = $1', [$expense->id]);
        $process = $this->startProcess('accept-document', $id, '1');
        $this->waitUntilBlocked(1);
        pg_query($other, 'commit');
        $this->assertSame('refused', $this->outcome($process));
        // Also for direct SQL that has not seen the change.
        pg_query($other, 'begin');
        pg_query_params($other, "select set_config('app.current_tenant_id', $1, true)", [$this->tenantA->id]);
        pg_query_params($other, 'update financial_transactions set amount = 800, version = 3 where id = $1', [$expense->id]);
        $this->assertSqlState('55P03', fn () => $this->inA(function () use ($id) {
            DB::statement("set local lock_timeout = '200ms'");
            DB::table('financial_document_decisions')->insert($this->decision($id, 'accepted', $this->manager, ['transaction_version' => 2]));
        }));
        pg_query($other, 'rollback');
    }

    public function test_a_rejection_and_a_posting_at_once(): void
    {
        $this->rule('expense', 0, 'before_posting');
        [$first, $second] = [$this->expense(), $this->expense()];
        [$one, $two] = [$this->clean($first), $this->clean($second)];
        $this->accept($one)->assertOk();
        $this->accept($two)->assertOk();

        // The rejection is first: nothing is posted without evidence.
        $other = $this->connect();
        pg_insert($other, 'financial_document_decisions', $this->decision($one, 'rejected', $this->manager)) ?: $this->fail(pg_last_error($other));
        $process = $this->startProcess('post-transaction', $first->id, '1');
        $this->waitUntilBlocked(1);
        pg_query($other, 'commit');
        $this->assertSame('refused', $this->outcome($process));

        // The posting is first: then evidence is only withdrawn.
        pg_query($other, 'begin');
        pg_query_params($other, "select set_config('app.current_tenant_id', $1, true)", [$this->tenantA->id]);
        pg_query_params($other, "update financial_transactions set status = 'posted', transaction_number = 99, posted_by_user_id = $2, posted_at = now() where id = $1", [$second->id, $this->manager->id]) ?: $this->fail(pg_last_error($other));
        $process = $this->startProcess('reject-document', $two, 'x');
        $this->waitUntilBlocked(1);
        pg_query($other, 'commit');
        $this->assertSame('refused', $this->outcome($process));
        $this->assertTrue($this->list($second)[0]['is_evidence']);
    }

    public function test_two_decisions_at_once_follow_each_other(): void
    {
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->posting($expense)->assertOk();
        $other = $this->connect();
        // A posted transaction cannot be locked, so the document is.
        pg_insert($other, 'financial_document_decisions', $this->decision($id, 'accepted', $this->manager)) ?: $this->fail(pg_last_error($other));
        $process = $this->startProcess('reject-document', $id, 'x');
        $this->waitUntilBlocked(1);
        $this->assertSqlState('55P03', fn () => $this->inA(function () use ($id) {
            DB::statement("set local lock_timeout = '200ms'");
            DB::table('financial_document_decisions')->insert($this->decision($id, 'accepted', $this->admin));
        }));
        pg_query($other, 'commit');
        $this->assertSame('refused', $this->outcome($process));
    }

    /** The scan is saved between the application's own checks and those of PostgreSQL. */
    public function test_a_finding_at_the_last_moment_is_explained(): void
    {
        $this->rule('expense', 0, 'before_posting');
        $expense = $this->expense();
        [$first, $second] = [$this->clean($expense), $this->clean($expense)];
        $scan = null;
        DB::listen(function ($query) use (&$scan) {
            if ($scan !== null && $query->connectionName === 'pgsql' && str_contains($query->sql, $scan[1])) {
                [$id, $scan] = [$scan[0], null];
                $this->scan($id, 'infected');
            }
        });
        $scan = [$first, 'from "document_states"'];
        $this->accept($first)->assertJsonValidationErrors('document');
        $this->assertNull($scan);
        $this->accept($second)->assertOk();
        $scan = [$second, 'select exists(select * from "document_evidence"'];
        $this->posting($expense)->assertJsonValidationErrors('documents');
        $this->assertNull($scan);
        $this->assertSame('draft', $this->fresh($expense)->status->value);
    }

    public function test_a_decision_of_a_transaction_that_began_earlier_is_still_the_latest(): void
    {
        $this->rule('expense', 0, 'before_posting');
        $expense = $this->expense();
        $id = $this->clean($expense);
        $other = $this->connect();
        $this->accept($id)->assertOk();
        pg_insert($other, 'financial_document_decisions', $this->decision($id, 'rejected', $this->manager)) ?: $this->fail(pg_last_error($other));
        pg_query($other, 'commit');
        $this->assertSame('rejected', $this->list($expense)[0]['decision']);
        $this->posting($expense)->assertJsonValidationErrors('documents');
    }

    public function test_nothing_is_posted_if_the_evidence_cannot_be_checked(): void
    {
        $draft = $this->draft(null, $this->box, 5);
        $owner = $this->owner();
        $owner->beginTransaction();
        try {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $definition = rtrim($owner->scalar("select pg_get_viewdef('financial_transaction_requirements'::regclass)"), '; ');
            $owner->statement("create or replace view financial_transaction_requirements as select * from ({$definition}) q where false");
            $owner->table('financial_transactions')->where('id', $draft)->update(['status' => 'posted', 'transaction_number' => 99, 'posted_by_user_id' => $this->poster->id, 'posted_at' => now()]);
            $this->fail('It was posted.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('could not be checked', $e->getMessage());
        } finally {
            $owner->rollBack();
        }
    }

    public function test_whether_there_is_evidence_is_told_only_to_people_who_may_see_documents(): void
    {
        $this->rule('expense', 0, 'follow_up');
        $expense = $this->expense();
        $this->accept($this->clean($expense))->assertOk();
        $viewer = $this->person('viewer', ['financial_transactions.view']);
        $this->evidence($expense, $viewer)->assertExactJson(['mode' => 'follow_up']);
        $this->posting($expense)->assertOk();
        $this->evidence($expense, $viewer)->assertExactJson(['mode' => 'follow_up']);
    }

    public function test_a_new_rule_and_a_posting_at_once(): void
    {
        [$first, $second] = [$this->expense(), $this->expense()];
        $third = $this->draft($this->account('THIRD', ['allows_overdraft' => true, 'type' => 'bank']), null, 5);
        // The posting is first: the rule waits, and does not apply to it.
        $other = $this->connect();
        pg_query_params($other, "update financial_transactions set status = 'posted', transaction_number = 99, posted_by_user_id = $2, posted_at = now() where id = $1", [$first->id, $this->manager->id]) ?: $this->fail(pg_last_error($other));
        $process = $this->startProcess('evidence-rule', json_encode(['kind' => 'expense', 'amount_from' => 0, 'mode' => 'follow_up']), '');
        $this->waitUntilBlocked(1);
        pg_query($other, 'commit');
        $this->assertSame('done', $this->outcome($process));
        $this->evidence($first)->assertJsonPath('mode', 'none');

        // Someone else adds the same rule: it is there once.
        pg_query($other, 'begin');
        pg_query_params($other, "select set_config('app.current_tenant_id', $1, true)", [$this->tenantA->id]);
        pg_insert($other, 'financial_document_rules', $this->newRule(['kind' => 'transfer', 'mode' => 'follow_up'])) ?: $this->fail(pg_last_error($other));
        $process = $this->startProcess('evidence-rule', json_encode(['kind' => 'transfer', 'amount_from' => 0, 'mode' => 'follow_up']), '');
        $this->waitUntilBlocked(1);
        pg_query($other, 'commit');
        $this->assertSame('refused', $this->outcome($process));

        // The rule is first: the posting waits, before it takes a number that others need, and obeys it.
        pg_query($other, 'begin');
        pg_query_params($other, "select set_config('app.current_tenant_id', $1, true)", [$this->tenantA->id]);
        pg_insert($other, 'financial_document_rules', $this->newRule(['mode' => 'before_posting'])) ?: $this->fail(pg_last_error($other));
        $process = $this->startProcess('post-transaction', $second->id, '1');
        $this->waitUntilBlocked(1);
        $this->assertTrue($this->inA(fn () => DB::scalar('select pg_try_advisory_xact_lock(hashtextextended(?, 0))', ["financial_transaction_number:{$this->tenantA->id}"])));
        // Direct SQL waits as well.
        $this->assertSqlState('55P03', fn () => $this->inA(function () use ($third) {
            DB::statement("set local lock_timeout = '200ms'");
            DB::table('financial_transactions')->where('id', $third)->update(['status' => 'posted', 'transaction_number' => 98, 'posted_by_user_id' => $this->manager->id, 'posted_at' => now()]);
        }));
        pg_query($other, 'commit');
        $this->assertSame('refused', $this->outcome($process));
    }

    public function test_decisions_rules_and_checks_are_isolated_and_permanent(): void
    {
        $this->rule('expense', 0, 'follow_up');
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->accept($id)->assertOk();
        $this->posting($expense)->assertOk();
        $stranger = $this->createUser($this->tenantB, 'b@b.test')->id;

        foreach ([...self::TABLES, 'document_evidence'] as $table) {
            $this->assertGreaterThan(0, $this->inA(fn () => DB::table($table)->count()), $table);
            $this->assertSame(0, $this->withDatabaseTenant($this->tenantB, fn () => DB::table($table)->count()), $table);
        }
        foreach (['document_evidence', 'financial_transaction_requirements'] as $view) {
            $this->assertStringContainsString('security_invoker=true', DB::scalar('select reloptions::text from pg_class where relname = ?', [$view]));
        }
        $this->assertSame(3, DB::table('pg_class')->whereIn('relname', self::TABLES)->where('relrowsecurity', true)->where('relforcerowsecurity', true)->count());
        foreach (self::TABLES as $table) {
            foreach (["update {$table} set tenant_id = tenant_id", "delete from {$table}", "truncate {$table} cascade"] as $sql) {
                $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->inA(fn () => DB::statement($sql)));
            }
        }
        // Neither backdated, nor for or by someone of another organization.
        foreach ([['created_at' => '2020-01-01'], ['tenant_id' => $this->tenantB->id]] as $wrong) {
            $this->assertSqlState(isset($wrong['tenant_id']) ? self::CHECK : self::INSUFFICIENT_PRIVILEGE, fn () => $this->decideDirectly($id, 'withdrawn', values: $wrong));
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->ruleDirectly($wrong));
        }
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->ruleDirectly(['number' => 9]));
        $this->assertSqlState('23503', fn () => $this->ruleDirectly(['created_by_user_id' => $stranger]));
        $this->assertSqlState(self::CHECK, fn () => $this->decideDirectly($id, 'withdrawn', values: ['decided_by_user_id' => $stranger]));
        $keys = DB::select("select pg_get_constraintdef(oid) as definition from pg_constraint where contype = 'f' and conrelid::regclass::text = any (?)", ['{'.implode(',', self::TABLES).'}']);
        $this->assertCount(8, $keys);
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^FOREIGN KEY \(tenant_id(\) REFERENCES tenants\(id|, .+\) REFERENCES \w+\(tenant_id, .+)\) ON DELETE RESTRICT$/', $key->definition);
        }

        // Nobody writes that evidence was there.
        $old = $this->inA(fn () => DB::table('financial_transactions')->where('status', 'posted')->where('id', '<>', $expense->id)->value('id'));
        $this->assertSqlState(self::CHECK, fn () => $this->inA(fn () => DB::table('financial_evidence_checks')->insert(['tenant_id' => $this->tenantA->id, 'financial_transaction_id' => $old])));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->inA(fn () => DB::table('financial_evidence_checks')->insert(['tenant_id' => $this->tenantA->id, 'financial_transaction_id' => $old, 'is_met' => true])));

        // At a stricter level, what others just saved would be missed.
        try {
            DB::statement('set session characteristics as transaction isolation level repeatable read');
            foreach ([fn () => $this->ruleDirectly(['amount_from' => 9]), fn () => $this->decideDirectly($id, 'withdrawn')] as $attempt) {
                $this->assertSqlState(self::CHECK, $attempt);
            }
        } finally {
            DB::statement('set session characteristics as transaction isolation level read committed');
        }
        // Both were refused only because of the level.
        $this->ruleDirectly(['amount_from' => 9]);
        $this->decideDirectly($id, 'withdrawn');
    }

    public function test_the_migration_can_be_undone_only_without_decisions_and_rules(): void
    {
        $migration = require database_path('migrations/2027_01_08_000001_accept_documents_as_evidence.php');
        $default = DB::getDefaultConnection();
        $as = function (callable $callback) use ($default) {
            DB::setDefaultConnection('pgsql_owner');
            try {
                DB::transaction($callback(...));
            } finally {
                DB::setDefaultConnection($default);
            }
        };
        $refusal = function () use ($as, $migration) {
            try {
                $as(function () use ($migration) {
                    $this->dropKeeping();
                    $migration->down();
                });
            } catch (QueryException $e) {
                return $e->getMessage();
            }

            return 'none';
        };
        // Only what the migrations before it refuse.
        $this->assertStringContainsString('financial_closings_none_check', $refusal());
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->accept($id)->assertOk();
        $this->assertStringContainsString('financial_document_decisions_none_check', $refusal());
        $this->owner()->statement('TRUNCATE tenants CASCADE');
        $as(function () use ($migration) {
            // Its function for the number of documents was replaced later. Up to here it brings back its own.
            $this->dropKeeping();
            $migration->down();
            $migration->up();
            $before = $this->protections();
            $migration->down();
            $this->assertStringNotContainsString('30 with those', $this->protections());
            $migration->up();
            $this->assertSame($before, $this->protections());
            (require database_path('migrations/2027_01_10_000001_keep_and_delete_documents.php'))->up();
            (require database_path('migrations/2027_01_11_000001_strengthen_the_keeping_of_documents.php'))->up();
        });
        $this->setUp();
        $this->rule('expense', 0, 'none');
        $this->assertStringContainsString('financial_document_rules_none_check', $refusal());
    }

    public function test_histories_begin_with_the_upload_again_after_undoing_that_rule_and_back(): void
    {
        $migration = require database_path('migrations/2027_01_09_000001_begin_document_histories_with_the_upload.php');
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_owner');
        try {
            // What the migrations before it refuse.
            $this->assertSqlState(self::CHECK, fn () => DB::transaction(function () use ($migration) {
                $this->dropKeeping();
                $migration->down();
            }));
            DB::statement('TRUNCATE tenants CASCADE');
            DB::transaction(function () use ($migration) {
                $this->dropKeeping();
                $before = $this->protections();
                $migration->down();
                $this->assertStringNotContainsString('begins with the upload', $this->protections());
                $migration->up();
                $this->assertSame($before, $this->protections());
                (require database_path('migrations/2027_01_10_000001_keep_and_delete_documents.php'))->up();
                (require database_path('migrations/2027_01_11_000001_strengthen_the_keeping_of_documents.php'))->up();
            });
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    private function protections(): string
    {
        return json_encode([DB::select("select proname, prosrc from pg_proc where pronamespace = 'public'::regnamespace order by 1"),
            DB::select('select tgrelid::regclass::text, tgname, pg_get_triggerdef(oid) from pg_trigger where not tgisinternal order by 1, 2'),
            DB::select("select relname, reloptions::text, relacl::text from pg_class where relnamespace = 'public'::regnamespace order by 1"),
            DB::select("select conrelid::regclass::text, conname, pg_get_constraintdef(oid) from pg_constraint where connamespace = 'public'::regnamespace order by 1, 2")]);
    }

    /** Someone assigned to the cashbox. */
    private function person(string $name, array $permissions): User
    {
        $user = $this->createUser($this->tenantA, "{$name}@a.test", $permissions, ['A1']);
        $this->assignTo($this->box, $user);

        return $user;
    }

    private function expense(string|int|float $amount = 5, array $attributes = []): FinancialTransaction
    {
        return $this->recorded('expense', $this->box, $amount, $attributes, $this->cashier);
    }

    private function rule(string $kind, string|int|float $from, string $mode): void
    {
        $this->send($this->admin, 'POST', '/financial-document-rules', ['kind' => $kind, 'amount_from' => $from, 'mode' => $mode])->assertCreated()->assertJson(['kind' => $kind, 'mode' => $mode, 'is_current' => true]);
    }

    private function upload(FinancialTransaction $transaction, ?User $user = null, ?string $contents = null): string
    {
        return $this->send($user ?? $this->cashier, 'POST', "/financial-transactions/{$transaction->id}/documents", [
            'file' => UploadedFile::fake()->createWithContent('x.pdf', $contents ?? $this->pdf(Str::random())), 'client_reference' => (string) Str::uuid(),
        ])->assertCreated()->json('id');
    }

    private function clean(FinancialTransaction $transaction, ?User $user = null, ?string $contents = null): string
    {
        // Someone who recorded and could upload it; for others, the administrator would have recorded it.
        $isReachable = $this->inA(fn () => in_array($this->box->id, $transaction->accountIds(), true));

        return tap($this->upload($transaction, $user ?? ($isReachable ? $this->cashier : $this->uploader()), $contents), fn (string $id) => $this->scan($id));
    }

    private function uploader(): User
    {
        return $this->inA(fn () => User::where('email', 'uploader@a.test')->first())
            ?? $this->createUser($this->tenantA, 'uploader@a.test', [...self::VIEW, 'financial_documents.upload', 'financial_accounts.oversee'], ['A1']);
    }

    /** Its record only, written directly. */
    private function documentOf(FinancialTransaction $transaction): string
    {
        return $this->inA(function () use ($transaction) {
            [$own, $id] = [['tenant_id' => $this->tenantA->id], (string) Str::uuid()];
            DB::table('documents')->insert([...$own, 'id' => $id, 'storage' => 'local', 'encryption_key' => 'test', 'original_name' => 'x.pdf', 'mime_type' => 'application/pdf',
                'size_bytes' => 5, 'sha256' => str_repeat('a', 64), 'client_reference' => (string) Str::uuid(), 'uploaded_by_user_id' => $this->cashier->id]);
            DB::table('financial_transaction_documents')->insert([...$own, 'document_id' => $id, 'financial_transaction_id' => $transaction->id]);

            return $id;
        });
    }

    /** As the scanner's role. */
    private function scan(string $id, string $result = 'clean'): void
    {
        DB::connection('pgsql_scanner')->transaction(function ($db) use ($id, $result) {
            $db->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $db->table('document_scans')->insert([
                'tenant_id' => $this->tenantA->id, 'document_id' => $id, 'result' => $result, 'sha256' => $db->table('documents')->where('id', $id)->value('sha256'),
                'finding' => $result === 'infected' ? 'Invented.Finding' : null, 'scanner' => 'Invented 1', 'signatures_at' => now()->subHour(),
            ]);
        });
    }

    private function accept(string $id, ?User $user = null, ?int $version = null): TestResponse
    {
        $version ??= $this->inA(fn () => DB::table('document_evidence as e')->join('financial_transactions as t', 't.id', 'e.financial_transaction_id')->where('document_id', $id)->value('version'));

        return $this->send($user ?? $this->decider($id), 'POST', "/financial-documents/{$id}/accept", ['version' => $version]);
    }

    /** The manager, unless the document is of an account that they do not reach. */
    private function decider(string $id): User
    {
        $accounts = $this->inA(fn () => (array) DB::table('document_evidence as e')->join('financial_transactions as t', 't.id', 'e.financial_transaction_id')->where('document_id', $id)->first(['source_account_id', 'destination_account_id']));

        return in_array($this->box->id, $accounts, true) ? $this->manager : ($this->inA(fn () => User::where('email', 'decider@a.test')->first())
            ?? $this->createUser($this->tenantA, 'decider@a.test', [...self::DECIDE, 'financial_accounts.oversee'], ['A1']));
    }

    private function reject(string $id, ?User $user = null): TestResponse
    {
        return $this->send($user ?? $this->manager, 'POST', "/financial-documents/{$id}/reject", ['reason' => 'Invented reason']);
    }

    private function withdraw(string $id, ?User $user = null): TestResponse
    {
        return $this->send($user ?? $this->manager, 'POST', "/financial-documents/{$id}/withdraw", ['reason' => 'Invented reason']);
    }

    /** Through its route, unlike postDraft(). */
    private function posting(FinancialTransaction $transaction, ?User $user = null): TestResponse
    {
        return $this->send($user ?? $this->manager, 'POST', "/financial-transactions/{$transaction->id}/post", ['version' => $this->fresh($transaction)->version]);
    }

    private function evidence(FinancialTransaction $transaction, ?User $user = null): TestResponse
    {
        return $this->send($user ?? $this->admin, 'GET', "/financial-transactions/{$transaction->id}/evidence");
    }

    private function list(FinancialTransaction $transaction, ?User $user = null): array
    {
        return $this->send($user ?? $this->manager, 'GET', "/financial-transactions/{$transaction->id}/documents")->assertOk()->json();
    }

    private function missing(?User $user = null): array
    {
        return $this->send($user ?? $this->manager, 'GET', '/financial-documents/missing')->assertOk()->json('data');
    }

    /** As the application's role, without its services. */
    private function decideDirectly(string $id, string $decision, ?User $user = null, array $values = []): void
    {
        $this->inA(fn () => DB::table('financial_document_decisions')->insert($this->decision($id, $decision, $user ?? $this->manager, $values)));
    }

    private function decision(string $id, string $decision, User $by, array $values = []): array
    {
        $version = $this->inA(fn () => DB::table('document_evidence as e')->join('financial_transactions as t', 't.id', 'e.financial_transaction_id')->where('document_id', $id)->value('version'));

        return ['tenant_id' => $this->tenantA->id, 'document_id' => $id, 'decision' => $decision, 'transaction_version' => $version, 'reason' => 'x', 'decided_by_user_id' => $by->id, ...$values];
    }

    private function ruleDirectly(array $values): void
    {
        $this->inA(fn () => DB::table('financial_document_rules')->insert($this->newRule($values)));
    }

    private function newRule(array $values): array
    {
        return ['tenant_id' => $this->tenantA->id, 'kind' => 'expense', 'amount_from' => 0, 'mode' => 'none', 'created_by_user_id' => $this->admin->id, ...$values];
    }

    private function inA(callable $callback, ?Tenant $tenant = null): mixed
    {
        return $this->withDatabaseTenant($tenant ?? $this->tenantA, $callback(...));
    }
}
