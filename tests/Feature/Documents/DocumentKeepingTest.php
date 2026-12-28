<?php

namespace Tests\Feature\Documents;

use App\Domain\Documents\DeletionList;
use App\Domain\Documents\DocumentStore;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Feature\Finance\FinanceTestCase;
use Tests\Feature\RunsConcurrently;

/** Removing, holding, deleting for good, and going back to a backup. The cashier records and uploads; two others decide on deletion. */
class DocumentKeepingTest extends FinanceTestCase
{
    use InventedFiles, RunsConcurrently;

    private const CHECK = '23514';

    private const VIEW = ['financial_transactions.view', 'financial_documents.view'];

    private const DELETE = [...self::VIEW, 'financial_documents.view_sensitive', 'financial_documents.delete'];

    private const TABLES = ['document_keeping_steps', 'financial_document_holds', 'financial_document_periods', 'document_erasures'];

    private FinancialAccount $box;

    private User $cashier;

    private User $first;

    private User $second;

    private string $list;

    protected function setUp(): void
    {
        parent::setUp();

        // Steps are dated by PostgreSQL.
        $this->travelBack();
        Storage::fake(DocumentStore::DISK);
        $this->list = sys_get_temp_dir().'/deleted'.bin2hex(random_bytes(6)).'/list.txt';
        config(['documents.key' => 'test:'.base64_encode(str_repeat('k', 32)), 'documents.max_disk_usage' => 100, 'documents.deletion_list' => $this->list]);
        $this->box = $this->account('BOX');
        $this->cashier = $this->person('cashier', [...self::VIEW, 'financial_documents.upload', 'financial_transactions.record_expense']);
        $this->first = $this->person('first', [...self::DELETE, 'financial_documents.accept']);
        $this->second = $this->person('second', self::DELETE);
        $this->postDraft($this->recorded('income', $this->box, 10000), $this->admin);
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            pg_close($connection);
        }
        @unlink($this->list);
        @rmdir(dirname($this->list));
        DB::disconnect('pgsql_scanner');

        parent::tearDown();
    }

    public function test_the_uploader_removes_a_wrong_file_from_a_draft_and_can_bring_it_back(): void
    {
        $this->rule();
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->accept($id)->assertOk();
        $this->remove($id, $this->first)->assertForbidden();
        $colleague = $this->person('colleague', [...self::VIEW, 'financial_documents.upload']);
        $this->remove($id, $colleague)->assertForbidden();
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'removed', $colleague));
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'restored', $this->cashier));
        $this->remove($id)->assertOk()->assertJson(['state' => 'removed', 'can_download' => false, 'is_evidence' => false]);
        $this->assertContains('financial_document.removed', $this->loggedEvents());

        // It counts for nothing any more, and nothing further happens to it.
        $this->posting($expense)->assertJsonValidationErrors('documents');
        $this->send($this->first, 'GET', "/financial-documents/{$id}/download")->assertConflict();
        $this->accept($id)->assertJsonValidationErrors('document');
        $this->remove($id)->assertJsonValidationErrors('document');
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'removed', $this->cashier));
        $this->erase(0);
        $this->assertTrue($this->hasFile($id));

        $this->bringBack($id)->assertOk()->assertJson(['state' => 'clean', 'is_evidence' => true]);
        $this->bringBack($id)->assertJsonValidationErrors('document');
        $this->assertSame(['restored', 'removed'], array_values(array_intersect(array_column($this->send($this->first, 'GET', "/financial-documents/{$id}/history")->json('data'), 'event'), ['removed', 'restored'])));
        $this->posting($expense)->assertOk();
        // From now on it is withdrawn instead.
        $this->remove($id)->assertJsonValidationErrors('status');
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'removed', $this->cashier));
    }

    public function test_a_removed_file_is_deleted_after_30_days_and_its_record_stays(): void
    {
        [$expense, $other] = [$this->expense(), $this->expense()];
        $id = $this->clean($expense, 'the same');
        $this->remove($id)->assertOk();
        $this->assertFalse($this->describe($this->clean($other, 'the same'))['is_same_file_used_elsewhere'] ?? false);
        $this->ageSteps($id, '29 days 23 hours');
        $this->erase(0);
        $this->bringBack($id)->assertOk();
        // The old removal does not count again.
        $this->ageSteps($id, '40 days');
        $this->erase(0);

        $this->remove($id)->assertOk();
        $this->ageSteps($id, '30 days 1 minute');
        $this->bringBack($id)->assertJsonValidationErrors('document');
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'restored', $this->cashier));
        $this->erase(1);
        $this->assertFalse($this->hasFile($id));
        $record = $this->record($id);
        $this->assertSame(['deleted', hash('sha256', $this->pdf('the same')), $this->cashier->id], [$record->original_name, $record->sha256, $record->uploaded_by_user_id]);
        $this->assertSame('deleted', $this->describe($id)['state']);
        $this->assertArrayNotHasKey('original_name', $this->describe($id));
        $this->assertSame([[$this->tenantA->id, $id]], app(DeletionList::class)->entries());
        $this->assertSame('erased', $this->send($this->first, 'GET', "/financial-documents/{$id}/history")->json('data.0.event'));
        $this->assertFalse($this->describe($this->rowsOf($other)[0])['is_same_file_used_elsewhere'] ?? false);
        $this->erase(0);
        $this->assertCount(1, $this->rows('document_erasures'));
    }

    public function test_two_people_delete_a_file_for_good_also_evidence_of_something_posted(): void
    {
        $this->rule();
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->accept($id)->assertOk();
        $this->posting($expense)->assertOk();
        $this->assertSame([], $this->missing());

        $this->request($id, ['reason' => ''])->assertJsonValidationErrors('reason');
        $this->request($id, ['ground' => 'x'])->assertJsonValidationErrors('ground');
        $this->request($id)->assertOk()->assertJson(['is_deletion_requested' => true, 'state' => 'clean']);
        $this->request($id)->assertJsonValidationErrors('document');
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'deletion_requested', $this->second, ['ground' => 'must_not_be_here', 'reason' => 'x']));
        $request = $this->send($this->second, 'GET', '/financial-documents/deletion-requests')->assertOk()->json('data.0');
        $this->assertSame([$id, 'must_not_be_here', 'Invented reason', $this->first->id], [$request['id'], $request['ground'], $request['reason'], $request['requested_by_user_id']]);

        // Not by the same person, also not by direct SQL.
        $this->confirm($id, $this->first)->assertJsonValidationErrors('request_id');
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'deletion_confirmed', $this->first, ['request_id' => $request['request_id']]));
        $this->confirm($id, $this->second, (string) Str::uuid())->assertJsonValidationErrors('request_id');
        // Until then it can be opened, to look at it.
        $this->send($this->second, 'GET', "/financial-documents/{$id}/download")->assertOk();
        $this->erase(0);

        $this->confirm($id)->assertOk()->assertJson(['state' => 'deleted', 'can_download' => false, 'is_evidence' => false, 'is_deletion_requested' => false]);
        $this->assertArrayNotHasKey('original_name', $this->describe($id));
        $this->send($this->first, 'GET', "/financial-documents/{$id}/download")->assertConflict();
        $this->assertSame([$expense->id], array_column($this->missing(), 'id'));
        $this->erase(1);
        $this->assertFalse($this->hasFile($id));
        $this->assertSame(['deleted', 'posted'], [$this->record($id)->original_name, $this->fresh($expense)->status->value]);
        $history = array_column($this->send($this->first, 'GET', "/financial-documents/{$id}/history")->json('data'), 'reason', 'event');
        $this->assertSame('Invented reason', $history['deletion_requested']);
        $this->assertArrayHasKey('deletion_confirmed', $history);

        // It is final.
        foreach (['remove', 'restore'] as $action) {
            $this->send($this->cashier, 'POST', "/financial-documents/{$id}/{$action}")->assertJsonValidationErrors('document');
        }
        $this->request($id)->assertJsonValidationErrors('document');
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'deletion_requested', $this->first, ['ground' => 'must_not_be_here', 'reason' => 'x']));
        $this->assertSame([], $this->send($this->second, 'GET', '/financial-documents/deletion-requests')->json('data'));
        foreach (['requested', 'confirmed'] as $step) {
            $this->assertContains("financial_document.deletion_{$step}", $this->loggedEvents());
        }
    }

    public function test_a_declined_request_cannot_be_confirmed_and_a_new_one_is_another(): void
    {
        $id = $this->clean($this->expense());
        $this->request($id)->assertOk();
        $old = $this->openRequest($id);
        $this->send($this->second, 'POST', "/financial-documents/{$id}/deletion/decline", ['request_id' => $old, 'reason' => ''])->assertJsonValidationErrors('reason');
        $this->send($this->second, 'POST', "/financial-documents/{$id}/deletion/decline", ['request_id' => $old, 'reason' => 'x'])->assertOk()->assertJson(['is_deletion_requested' => false, 'state' => 'clean']);
        $this->request($id)->assertOk();
        $this->confirm($id, $this->second, $old)->assertJsonValidationErrors('request_id');
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'deletion_confirmed', $this->second, ['request_id' => $old]));
        // Nor one of another document.
        $other = $this->clean($this->expense());
        $this->request($other)->assertOk();
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'deletion_confirmed', $this->second, ['request_id' => $this->openRequest($other)]));
        $this->confirm($id)->assertOk();
    }

    public function test_deletion_needs_every_permission_and_an_account(): void
    {
        $id = $this->clean($this->expense());
        $values = ['ground' => 'must_not_be_here', 'reason' => 'x'];
        foreach (self::DELETE as $i => $missing) {
            $user = $this->person("without{$i}", array_values(array_diff(self::DELETE, [$missing])));
            $this->request($id, [], $user)->assertForbidden();
            $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'deletion_requested', $user, $values));
        }
        $stranger = $this->createUser($this->tenantA, 'stranger@a.test', self::DELETE, ['A1']);
        $elsewhere = $this->createUser($this->tenantA, 'elsewhere@a.test', [...self::DELETE, 'financial_accounts.oversee'], ['A2']);
        foreach ([$stranger, $elsewhere] as $user) {
            $this->request($id, [], $user)->assertForbidden();
            $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'deletion_requested', $user, $values));
        }
        // Nor someone who no longer has the account.
        $former = $this->person('former', self::DELETE);
        $this->prepare($this->tenantA, fn () => DB::table('financial_account_assignments')->where('user_id', $former->id)->update(['ended_at' => now(), 'ended_by_user_id' => $this->admin->id]));
        $this->request($id, [], $former)->assertForbidden();
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'deletion_requested', $former, $values));
        $this->request($id)->assertOk();
        $request = $this->openRequest($id);
        foreach ([$stranger, $elsewhere] as $user) {
            $this->confirm($id, $user, $request)->assertForbidden();
            $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'deletion_confirmed', $user, ['request_id' => $request]));
            $this->assertSame([], $this->send($user, 'GET', '/financial-documents/deletion-requests')->json('data'));
        }

        // Without the right to sensitive documents, only ordinary ones.
        $ordinary = $this->person('ordinary', array_values(array_diff(self::DELETE, ['financial_documents.view_sensitive'])));
        $this->confirm($id, $ordinary, $request)->assertForbidden();
        $this->assertSame([], $this->send($ordinary, 'GET', '/financial-documents/deletion-requests')->json('data'));
        $this->send($this->first, 'POST', "/financial-documents/{$id}/sensitivity", ['is_sensitive' => false])->assertOk();
        $this->assertCount(1, $this->send($ordinary, 'GET', '/financial-documents/deletion-requests')->json('data'));
        $this->confirm($id, $ordinary, $request)->assertOk();

        // Removing needs the permission to upload.
        $own = $this->clean($this->expense());
        $this->prepare($this->tenantA, fn () => DB::table('user_roles')->where('user_id', $this->cashier->id)->delete());
        $this->asTenant($this->tenantA, fn () => $this->attachRole($this->cashier, $this->createRole('less', self::VIEW)));
        $this->remove($own)->assertForbidden();
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($own, 'removed', $this->cashier));
    }

    public function test_a_hold_stops_everything_until_it_is_released(): void
    {
        $expense = $this->expense();
        [$removed, $requested, $confirmed] = [$this->clean($expense), $this->clean($expense), $this->clean($expense)];
        $this->remove($removed)->assertOk();
        $this->ageSteps($removed, '31 days');
        $this->request($requested)->assertOk();
        $this->request($confirmed)->assertOk();
        $this->confirm($confirmed)->assertOk();

        $this->hold($expense, true, $this->first)->assertForbidden();
        $local = $this->person('local', [...self::VIEW, 'financial_documents.manage_rules']);
        $blind = $this->createUser($this->tenantA, 'blind@a.test', ['financial_documents.manage_rules'], [], ['organization_wide_access' => true]);
        foreach ([$local, $blind] as $user) {
            $this->hold($expense, true, $user)->assertForbidden();
            $this->assertSqlState(self::CHECK, fn () => $this->holdDirectly($expense, 'placed', $user));
        }
        $this->hold($expense, false)->assertJsonValidationErrors('is_on_hold');
        $this->assertSqlState(self::CHECK, fn () => $this->holdDirectly($expense, 'released', $this->admin));
        $this->hold($expense, true)->assertOk()->assertJson(['is_on_hold' => true, 'history' => [['step' => 'placed', 'reason' => 'Audit']]]);
        $this->hold($expense, true)->assertJsonValidationErrors('is_on_hold');
        $this->assertSqlState(self::CHECK, fn () => $this->holdDirectly($expense, 'placed', $this->admin));
        $this->assertTrue($this->describe($requested)['is_on_hold']);

        $new = $this->clean($expense);
        $this->remove($new)->assertJsonValidationErrors('document');
        $this->request($new)->assertJsonValidationErrors('document');
        $this->confirm($requested)->assertJsonValidationErrors('document');
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($new, 'removed', $this->cashier));
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($new, 'deletion_requested', $this->first, ['ground' => 'must_not_be_here', 'reason' => 'x']));
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($requested, 'deletion_confirmed', $this->second, ['request_id' => $this->openRequest($requested)]));
        // Not even what was decided before, as long as the file is there. And the scanner's role cannot do it by itself.
        $this->erase(0);
        foreach ([[$removed, 'removal'], [$confirmed, 'deletion'], [$new, 'deletion']] as [$id, $kind]) {
            $this->assertTrue($this->hasFile($id));
            $this->assertSqlState(self::CHECK, fn () => $this->eraseDirectly($id, $kind));
        }

        $this->hold($expense, false)->assertOk()->assertJson(['is_on_hold' => false]);
        $this->assertSqlState(self::CHECK, fn () => $this->eraseDirectly($new, 'deletion'));
        $this->assertSqlState(self::CHECK, fn () => $this->eraseDirectly($removed, 'deletion'));
        $this->erase(2);
        $this->assertSame([false, true, false, true], array_map($this->hasFile(...), [$removed, $requested, $confirmed, $new]));
        $this->assertCount(2, $this->send($this->admin, 'GET', "/financial-transactions/{$expense->id}/document-hold")->json('history'));
        $this->send($this->first, 'GET', "/financial-transactions/{$expense->id}/document-hold")->assertForbidden();
    }

    public function test_documents_are_kept_for_the_period_and_then_listed_but_never_deleted_by_themselves(): void
    {
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->posting($expense)->assertOk();
        // Without a period, for good.
        $this->assertNull($this->describe($id)['kept_until']);
        $this->request($id, ['ground' => 'period_over'])->assertJsonValidationErrors('ground');

        $this->send($this->admin, 'POST', '/financial-document-periods', ['years' => 4])->assertJsonValidationErrors('years');
        $this->assertSqlState(self::CHECK, fn () => $this->periodDirectly(4));
        $this->assertSqlState(self::CHECK, fn () => $this->periodDirectly(5, $this->first));
        $this->send($this->admin, 'POST', '/financial-document-periods', ['years' => 7])->assertCreated()->assertJsonPath('0.years', 7);
        $this->send($this->admin, 'POST', '/financial-document-periods', ['years' => 7])->assertJsonValidationErrors('years');
        $this->send($this->admin, 'POST', '/financial-document-periods', ['years' => 5])->assertCreated()->assertJsonPath('0.number', 2);
        // The year of the transaction, whichever month it began in, and five more.
        $this->assertSame('2032-06-10', $this->describe($id)['kept_until']);
        $this->assertSame([], $this->due());
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'deletion_requested', $this->first, ['ground' => 'period_over', 'reason' => 'x']));

        $this->date($expense, now()->subYears(6)->toDateString());
        $this->assertSame([], $this->due());
        $this->date($expense, now()->subYears(6)->subDay()->toDateString());
        $this->assertSame([$id], array_column($this->due(), 'id'));
        $this->erase(0);
        $this->assertTrue($this->hasFile($id));
        $this->request($id, ['ground' => 'period_over'])->assertOk();

        // A longer period meanwhile, or a later reversal, which keeps both together.
        $this->inA(fn () => DB::table('financial_document_periods')->insert(['tenant_id' => $this->tenantA->id, 'years' => 6, 'created_by_user_id' => $this->admin->id]));
        $this->confirm($id)->assertJsonValidationErrors('ground');
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'deletion_confirmed', $this->second, ['request_id' => $this->openRequest($id)]));
        $this->inA(fn () => DB::table('financial_document_periods')->insert(['tenant_id' => $this->tenantA->id, 'years' => 5, 'created_by_user_id' => $this->admin->id]));
        $reversal = $this->reversed($this->fresh($expense));
        $its = $this->clean($reversal, uploader: $this->admin);
        // A draft changes nothing.
        $this->date($reversal, now()->toDateString());
        $this->assertCount(1, $this->due());
        $this->postDraft($reversal, $this->poster);
        $this->date($reversal, now()->subYears(6)->toDateString());
        $this->assertSame([], $this->due());
        $until = $this->fresh($reversal)->transaction_date->addYears(6)->toDateString();
        $this->assertSame([$until, $until], [$this->describe($id)['kept_until'], $this->describe($its, $this->admin)['kept_until']]);
        $this->date($reversal, now()->subYears(6)->subDay()->toDateString());
        $this->assertEqualsCanonicalizing([$id, $its], array_column($this->due(), 'id'));
        $this->confirm($id)->assertOk();
        $this->assertSame([$its], array_column($this->due(), 'id'));
    }

    public function test_documents_of_a_cancelled_draft_are_listed_after_a_year(): void
    {
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->assertNull($this->describe($id)['kept_until']);
        $this->send($this->admin, 'POST', "/financial-transactions/{$expense->id}/cancel", ['reason' => 'x'])->assertOk();
        $this->assertSame([], $this->due());
        $this->request($id, ['ground' => 'period_over'])->assertJsonValidationErrors('ground');
        $this->withoutTriggers(fn ($owner) => $owner->table('financial_transactions')->where('id', $expense->id)->update(['cancelled_at' => now()->subYear()->subDay()]));
        $this->assertSame([$id], array_column($this->due(), 'id'));
        $this->request($id, ['ground' => 'period_over'])->assertOk();
        $this->confirm($id)->assertOk();
    }

    public function test_removed_and_deleted_files_make_room_but_not_without_end(): void
    {
        $expense = $this->expense();
        $ids = array_map(fn () => $this->clean($expense), range(1, 10));
        $this->uploading($expense)->assertJsonValidationErrors('file');
        $this->remove($ids[0])->assertOk();
        $this->clean($expense);
        $this->bringBack($ids[0])->assertJsonValidationErrors('file');
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($ids[0], 'restored', $this->cashier));
        $this->remove($ids[1])->assertOk();
        $this->bringBack($ids[0])->assertOk();
        $this->request($ids[2])->assertOk();
        $this->confirm($ids[2])->assertOk();
        $this->clean($expense);
        $this->uploading($expense)->assertJsonValidationErrors('file');
        $this->assertSqlState(self::CHECK, fn () => $this->inA(fn () => $this->documentOf($expense)));
        $this->remove($ids[3])->assertOk();
        $this->send($this->admin, 'POST', "/financial-transactions/{$expense->id}/cancel", ['reason' => 'x'])->assertOk();
        $this->bringBack($ids[1])->assertJsonValidationErrors('status');
        $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($ids[1], 'restored', $this->cashier));
    }

    public function test_a_draft_is_not_posted_with_evidence_that_is_just_removed(): void
    {
        $this->rule();
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->accept($id)->assertOk();
        $other = $this->connect();
        pg_insert($other, 'document_keeping_steps', $this->newStep($id, 'removed', $this->cashier)) ?: $this->fail(pg_last_error($other));
        $process = $this->startProcess('post-transaction', $expense->id, (string) $this->fresh($expense)->version);
        $this->waitUntilBlocked(1);
        pg_query($other, 'commit');
        $this->assertSame('refused', $this->outcome($process));
        $this->assertSame('draft', $this->fresh($expense)->status->value);
    }

    public function test_the_latest_step_counts_also_if_its_transaction_began_earlier(): void
    {
        $expense = $this->expense();
        $id = $this->clean($expense);
        [$one, $two] = [$this->connect(), $this->connect()];
        $this->remove($id)->assertOk();
        $this->bringBack($id)->assertOk();
        pg_insert($one, 'document_keeping_steps', $this->newStep($id, 'removed', $this->cashier)) ?: $this->fail(pg_last_error($one));
        pg_query($one, 'commit');
        $this->assertSame('removed', $this->describe($id)['state']);

        $this->hold($expense, true)->assertOk();
        $this->hold($expense, false)->assertOk();
        pg_insert($two, 'financial_document_holds', $this->newHold($expense, 'placed', $this->admin)) ?: $this->fail(pg_last_error($two));
        pg_query($two, 'commit');
        $this->assertTrue($this->describe($id)['is_on_hold']);
    }

    /** Of a posted transaction, which cannot be locked itself. */
    public function test_two_people_at_once_neither_ask_twice_nor_exceed_the_limit(): void
    {
        $expense = $this->expense();
        $ids = array_map(fn () => $this->clean($expense), range(1, 10));
        $this->remove($ids[0])->assertOk();
        $this->posting($expense)->assertOk();

        $other = $this->connect();
        pg_insert($other, 'document_keeping_steps', $this->newStep($ids[1], 'deletion_requested', $this->first, ['ground' => 'must_not_be_here', 'reason' => 'x'])) ?: $this->fail(pg_last_error($other));
        $process = $this->startProcess('request-deletion', $ids[1], 'x');
        $this->waitUntilBlocked(1);
        pg_query($other, 'commit');
        $this->assertSame('refused', $this->outcome($process));

        // Both by direct SQL: a tenth document, and one that comes back.
        [$one, $two] = [$this->connect(), $this->connect()];
        $new = ['tenant_id' => $this->tenantA->id, 'id' => (string) Str::uuid(), 'storage' => 'local', 'encryption_key' => 'test', 'original_name' => 'x.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => 5, 'sha256' => str_repeat('a', 64), 'client_reference' => (string) Str::uuid(), 'uploaded_by_user_id' => $this->cashier->id];
        pg_insert($one, 'documents', $new) ?: $this->fail(pg_last_error($one));
        pg_insert($one, 'financial_transaction_documents', ['tenant_id' => $this->tenantA->id, 'document_id' => $new['id'], 'financial_transaction_id' => $expense->id]) ?: $this->fail(pg_last_error($one));
        pg_send_query_params($two, 'insert into document_keeping_steps (tenant_id, document_id, step, actor_user_id) values ($1, $2, $3, $4)', [$this->tenantA->id, $ids[0], 'restored', $this->cashier->id]);
        $this->waitUntilBlocked(1);
        pg_query($one, 'commit');
        $this->assertStringContainsString('at most ten', (string) pg_result_error(pg_get_result($two)));
    }

    /** At a stricter level PostgreSQL would not see what someone else just decided. */
    public function test_a_stricter_isolation_level_is_refused(): void
    {
        $expense = $this->expense();
        $id = $this->clean($expense);
        $other = $this->connect();
        foreach ([
            'document_keeping_steps' => $this->newStep($id, 'removed', $this->cashier), 'financial_document_holds' => $this->newHold($expense, 'placed', $this->admin),
            'financial_document_periods' => ['tenant_id' => $this->tenantA->id, 'years' => 5, 'created_by_user_id' => $this->admin->id],
        ] as $table => $row) {
            pg_query($other, 'rollback');
            pg_query($other, 'begin isolation level repeatable read');
            pg_query_params($other, "select set_config('app.current_tenant_id', $1, true)", [$this->tenantA->id]);
            $this->assertFalse(@pg_insert($other, $table, $row));
            $this->assertStringContainsString('READ COMMITTED', pg_last_error($other), $table);
        }
        $this->assertThrows(fn () => $this->asScanner(function ($db) use ($id) {
            $db->rollBack();
            $db->beginTransaction();
            $db->statement('set transaction isolation level repeatable read');
            $db->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $db->affectingStatement("insert into document_erasures (tenant_id, document_id, kind) values (?, ?, 'listed')", [$this->tenantA->id, $id]);
        }), QueryException::class, 'READ COMMITTED');
    }

    public function test_a_hold_keeps_files_that_cannot_be_scanned_but_not_infected_ones(): void
    {
        $expense = $this->expense();
        $unscannable = $this->uploading($expense)->json('id');
        $this->scan($unscannable, 'unscannable');
        $this->ageScans($unscannable, '8 days');
        // Placed while the program is about to delete it.
        $other = $this->connect();
        pg_insert($other, 'financial_document_holds', $this->newHold($expense, 'placed', $this->admin)) ?: $this->fail(pg_last_error($other));
        $process = $this->startScan();
        $this->waitUntilBlocked(1, 'pgsql_scanner');
        pg_query($other, 'commit');
        $this->assertSame(0, $process->wait(), $process->getErrorOutput());
        $this->assertTrue($this->hasFile($unscannable));

        $this->scan($infected = $this->uploading($expense)->json('id'), 'infected');
        $this->erase(1);
        $this->assertSame([true, false], array_map($this->hasFile(...), [$unscannable, $infected]));
        $this->hold($expense, false)->assertOk();
        $this->erase(1);
    }

    /** Both services lock the draft first. Otherwise each could wait for what the other has. */
    public function test_a_hold_and_a_removal_at_once_follow_each_other(): void
    {
        $expense = $this->expense();
        [$one, $two] = [$this->clean($expense), $this->clean($expense)];
        foreach (['service', 'sql'] as $i => $way) {
            [$remover, $holder] = [$this->connect(), $this->connect()];
            pg_query_params($remover, 'select 1 from financial_transactions where id = $1 for update', [$expense->id]);
            $row = $this->newHold($expense, 'placed', $this->admin);
            $process = $way === 'service' ? $this->startProcess('hold-documents', $expense->id, 'x')
                : pg_send_query_params($holder, 'insert into financial_document_holds (tenant_id, financial_transaction_id, step, reason, actor_user_id) values ($1, $2, $3, $4, $5)', array_values($row));
            $this->waitUntilBlocked(1);
            $this->assertNotFalse(pg_insert($remover, 'document_keeping_steps', $this->newStep([$one, $two][$i], 'removed', $this->cashier)), pg_last_error($remover));
            pg_query($remover, 'commit');
            if ($way === 'service') {
                $this->assertSame('done', $this->outcome($process));
                $this->hold($expense, false)->assertOk();
            } else {
                $this->assertSame('', (string) pg_result_error(pg_get_result($holder)));
                pg_query($holder, 'commit');
            }
        }
        $this->assertTrue($this->describe($one)['is_on_hold']);
    }

    public function test_a_request_of_someone_who_lost_the_right_cannot_be_confirmed(): void
    {
        $lose = [
            fn (User $user) => DB::table('users')->where('id', $user->id)->update(['is_active' => false]),
            fn (User $user) => DB::table('user_roles')->where('user_id', $user->id)->delete(),
            fn (User $user) => DB::table('financial_account_assignments')->where('user_id', $user->id)->update(['ended_at' => now(), 'ended_by_user_id' => $this->admin->id]),
            null,
        ];
        foreach ($lose as $i => $change) {
            $id = $this->clean($this->expense());
            $user = $this->person("former{$i}", array_values(array_diff(self::DELETE, $change === null ? ['financial_documents.view_sensitive'] : [])));
            $mark = fn (bool $isSensitive) => $this->send($this->first, 'POST', "/financial-documents/{$id}/sensitivity", ['is_sensitive' => $isSensitive])->assertOk();
            $change === null && $mark(false);
            $this->request($id, [], $user)->assertOk();
            $change === null ? $mark(true) : $this->prepare($this->tenantA, fn () => $change($user));
            $this->confirm($id)->assertJsonValidationErrors('request_id');
            $this->assertSqlState(self::CHECK, fn () => $this->stepDirectly($id, 'deletion_confirmed', $this->second, ['request_id' => $this->openRequest($id)]));
            // Two others can still do it.
            $this->send($this->second, 'POST', "/financial-documents/{$id}/deletion/decline", ['request_id' => $this->openRequest($id), 'reason' => 'x'])->assertOk();
            $this->request($id)->assertOk();
            $this->confirm($id)->assertOk();
        }
    }

    /** After a restore that lost it, someone brings it back again, however old the backup is. */
    public function test_on_hold_a_removed_document_can_be_brought_back_after_30_days(): void
    {
        $expense = $this->expense();
        [$id, $gone] = [$this->clean($expense), $this->clean($expense)];
        foreach ([$id, $gone] as $document) {
            $this->remove($document)->assertOk();
            $this->ageSteps($document, '31 days');
        }
        $this->artisan('documents:check')->expectsOutputToContain("the next run of documents:scan deletes (removal): {$this->tenantA->id}/{$id}")->assertSuccessful();
        $this->bringBack($id)->assertJsonValidationErrors('document');
        $this->hold($expense, true)->assertOk();
        $this->bringBack($id)->assertOk()->assertJson(['state' => 'clean']);
        Storage::disk(DocumentStore::DISK)->delete("{$this->tenantA->id}/{$gone}");
        $this->bringBack($gone)->assertJsonValidationErrors('document');
        $this->hold($expense, false)->assertOk();
        $this->erase(0);
        $this->assertTrue($this->hasFile($id));
    }

    public function test_the_list_names_only_files_that_go_and_survives_half_a_line(): void
    {
        $list = app(DeletionList::class);
        [$tenant, $one, $two, $three] = [$this->tenantA->id, ...array_map(fn () => (string) Str::uuid(), range(1, 3))];
        $list->add($tenant, $one);
        // As left by a full disk. Its file was not deleted yet.
        file_put_contents($this->list, '2026-01-01T00:00:00Z '.substr($tenant, 0, 20), FILE_APPEND);
        $this->assertSame([[$tenant, $one]], $list->entries());
        $list->add($tenant, $two);
        $this->assertSame([[$tenant, $one], [$tenant, $two]], $list->entries());
        // As left by an editor.
        file_put_contents($this->list, rtrim(file_get_contents($this->list)));
        $list->add($tenant, $three);
        $this->assertSame([[$tenant, $one], [$tenant, $two], [$tenant, $three]], $list->entries());
        $this->assertSame(3, substr_count(file_get_contents($this->list), "\n"));

        // Two programs do not write at once.
        $process = new Process([PHP_BINARY, '-r', '$f = fopen($argv[1], "a"); flock($f, LOCK_EX); echo "x"; usleep(700000); fwrite($f, $argv[2]);', $this->list, '2026-01-01T00:00:00Z '.$tenant.' '.($four = (string) Str::uuid())."\n"]);
        $process->start();
        $process->waitUntil(fn () => true);
        $list->add($tenant, $five = (string) Str::uuid());
        $this->assertSame([$four, $five], array_slice(array_column($list->entries(), 1), -2));
        $process->wait();
    }

    public function test_administrators_still_see_that_a_removed_file_was_infected(): void
    {
        $expense = $this->expense();
        [$removed, $deleted] = [$this->clean($expense), $this->clean($expense)];
        $this->scan($removed, 'infected');
        $this->scan($deleted, 'infected');
        $this->remove($removed)->assertOk();
        $this->request($deleted)->assertOk();
        $this->confirm($deleted)->assertOk();
        // Deletion counts above the finding, or the file would seem to be there.
        $this->assertSame(['removed', 'deleted'], [$this->describe($removed)['state'], $this->describe($deleted)['state']]);
        $overview = $this->send($this->admin, 'GET', '/financial-documents/scanning')->assertOk()->assertJson(['infected' => 2])->json('blocked');
        $this->assertEqualsCanonicalizing([[$removed, 'removed', true, true], [$deleted, 'deleted', true, true]], array_map(fn ($row) => [$row['id'], $row['state'], $row['was_clean'], $row['is_infected']], $overview));
    }

    public function test_a_document_that_goes_while_it_is_read_is_explained(): void
    {
        $id = $this->clean($this->expense());
        $this->app->instance(DocumentStore::class, new class(fn () => $this->stepDirectly($id, 'removed', $this->cashier)) extends DocumentStore
        {
            public function __construct(private readonly \Closure $meanwhile) {}

            public function read(string $tenantId, string $documentId, string $keyName, string $sha256): string
            {
                return tap(parent::read($tenantId, $documentId, $keyName, $sha256), $this->meanwhile);
            }
        });
        $this->send($this->first, 'GET', "/financial-documents/{$id}/download")->assertConflict()->assertJson(['message' => 'The document was removed.']);
    }

    public function test_a_file_that_goes_just_before_it_is_read_is_explained(): void
    {
        $id = $this->clean($this->expense());
        $this->request($id)->assertOk();
        $this->app->instance(DocumentStore::class, new class(function () use ($id) {
            $this->stepDirectly($id, 'deletion_confirmed', $this->second, ['request_id' => $this->openRequest($id)]);
            Storage::disk(DocumentStore::DISK)->delete("{$this->tenantA->id}/{$id}");
        }) extends DocumentStore
        {

            public function __construct(private readonly \Closure $meanwhile) {}

            public function read(string $tenantId, string $documentId, string $keyName, string $sha256): string
            {
                ($this->meanwhile)();

                return parent::read($tenantId, $documentId, $keyName, $sha256);
            }
        });
        $this->send($this->first, 'GET', "/financial-documents/{$id}/download")->assertConflict()->assertJson(['message' => 'The file was deleted for good.']);
        $this->assertNotContains('financial_document.unreadable', $this->loggedEvents());
    }

    public function test_whoever_may_only_upload_learns_nothing_about_decisions(): void
    {
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->accept($id)->assertOk();
        $this->remove($id)->assertOk();
        $uploader = $this->person('uploader', ['financial_transactions.view', 'financial_documents.upload']);
        $answer = $this->send($uploader, 'POST', "/financial-documents/{$id}/restore")->assertOk()->json();
        $this->assertEqualsCanonicalizing(['id', 'state', 'mime_type', 'size_bytes', 'created_at', 'can_download', 'can_accept'], array_keys($answer));
    }

    public function test_the_year_of_a_cancelled_draft_ends_on_the_day_in_utc(): void
    {
        $expense = $this->expense();
        $this->clean($expense);
        $this->send($this->admin, 'POST', "/financial-transactions/{$expense->id}/cancel", ['reason' => 'x'])->assertOk();
        $this->withoutTriggers(fn ($owner) => $owner->table('financial_transactions')->where('id', $expense->id)->update(['cancelled_at' => '2026-03-01 23:30:00+00']));
        $this->assertSame('2027-03-01', $this->inA(function () {
            DB::statement("set local time zone 'Africa/Cairo'");

            return DB::table('document_keeping')->value('kept_until');
        }));
    }

    public function test_two_periods_at_once_are_numbered_one_after_the_other(): void
    {
        [$one, $two] = [$this->connect(), $this->connect()];
        $sql = 'insert into financial_document_periods (tenant_id, years, created_by_user_id) values ($1, $2, $3)';
        pg_query_params($one, $sql, [$this->tenantA->id, 5, $this->admin->id]) ?: $this->fail(pg_last_error($one));
        pg_send_query_params($two, $sql, [$this->tenantA->id, 6, $this->admin->id]);
        $this->waitUntilBlocked(1);
        pg_query($one, 'commit');
        $this->assertSame('', (string) pg_result_error(pg_get_result($two)));
        pg_query($two, 'commit');
        $this->assertSame([5, 6], $this->inA(fn () => DB::table('financial_document_periods')->orderBy('number')->pluck('years')->all()));
    }

    public function test_a_file_deleted_during_the_comparison_is_not_reported(): void
    {
        $id = $this->clean($this->expense());
        $this->request($id)->assertOk();
        $delete = function () use ($id) {
            $this->stepDirectly($id, 'deletion_confirmed', $this->second, ['request_id' => $this->openRequest($id)]);

            return false;
        };
        $this->app->instance(DocumentStore::class, new class($delete) extends DocumentStore
        {
            public function __construct(private readonly \Closure $delete) {}

            public function exists(string $tenantId, string $documentId): bool
            {
                return ($this->delete)();
            }
        });
        $this->artisan('documents:check')->expectsOutputToContain('Checked: 1. Problems: 0.')->assertSuccessful();
    }

    /** The clean-up as another program. */
    private function startScan(): Process
    {
        $process = new Process([PHP_BINARY, 'artisan', 'documents:scan'], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => DB::getDatabaseName(), 'DB_URL' => '',
            'DOCUMENTS_ROOT' => Storage::disk(DocumentStore::DISK)->path(''), 'DOCUMENTS_KEY' => config('documents.key'), 'DOCUMENTS_DELETION_LIST' => $this->list], timeout: 20);
        $process->start();

        return $process;
    }

    public function test_the_file_stays_if_someone_brings_it_back_or_holds_it_at_the_last_moment(): void
    {
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->request($id)->assertOk();
        $this->confirm($id)->assertOk();
        $other = $this->connect();
        pg_insert($other, 'financial_document_holds', $this->newHold($expense, 'placed', $this->admin)) ?: $this->fail(pg_last_error($other));
        $process = $this->startScan();
        $this->waitUntilBlocked(1, 'pgsql_scanner');
        pg_query($other, 'commit');
        $this->assertSame(0, $process->wait(), $process->getErrorOutput());
        $this->assertTrue($this->hasFile($id));
        $this->assertSame([], $this->rows('document_erasures'));
        // A list that named it would delete it after the next restore.
        $this->assertSame([], app(DeletionList::class)->entries());
        $this->hold($expense, false)->assertOk();
        $this->erase(1);
    }

    public function test_nothing_is_deleted_without_the_list_and_one_bad_file_does_not_stop_the_others(): void
    {
        $expense = $this->expense();
        $ids = [$this->clean($expense), $this->clean($expense)];
        foreach ($ids as $id) {
            $this->request($id)->assertOk();
            $this->confirm($id)->assertOk();
        }
        // Inside the folder, a restore would overwrite it.
        config(['documents.deletion_list' => Storage::disk(DocumentStore::DISK)->path('list.txt')]);
        $this->erase(0, isComplete: false);
        $this->assertSame([true, true], array_map($this->hasFile(...), $ids));
        $this->assertSame([], $this->rows('document_erasures'));
        $this->assertContains('financial_document.contents_not_deleted', $this->loggedEvents());

        config(['documents.deletion_list' => $this->list]);
        $store = app(DocumentStore::class);
        $this->app->instance(DocumentStore::class, $this->stuckStore($ids[0]));
        $this->erase(1, isComplete: false);
        $this->assertSame([true, false], array_map($this->hasFile(...), $ids));
        // It is final all the same, and the next run makes up for it.
        $this->assertSame('deleted', $this->describe($ids[0])['state']);
        $this->artisan('documents:check')->expectsOutputToContain("not deleted: {$this->tenantA->id}/{$ids[0]}")->assertFailed();
        $this->app->instance(DocumentStore::class, $store);
        $this->erase(1);
        // Each once.
        $this->assertCount(2, app(DeletionList::class)->entries());
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->list)), -4));
    }

    public function test_after_a_restore_deleted_files_do_not_come_back(): void
    {
        $this->artisan('documents:delete-again')->expectsOutputToContain('no list')->assertFailed();
        $expense = $this->expense();
        [$deleted, $kept, $later] = [$this->clean($expense), $this->clean($expense), $this->clean($expense)];
        $disk = Storage::disk(DocumentStore::DISK);
        $files = [];
        foreach ([$deleted, $later] as $id) {
            $files[$id] = $disk->get("{$this->tenantA->id}/{$id}");
            $this->request($id)->assertOk();
            $this->confirm($id)->assertOk();
        }
        $this->erase(2);

        // Only the files are older: the next run notices.
        $disk->put("{$this->tenantA->id}/{$deleted}", $files[$deleted]);
        $this->erase(1);

        // The database is older as well: it does not know that one was deleted, nor that another ever existed.
        $this->owner()->transaction(function ($owner) use ($deleted, $later) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            foreach (['document_erasures', 'document_keeping_steps'] as $table) {
                $owner->table($table)->delete();
            }
            foreach (['document_scans', 'document_events', 'financial_transaction_documents'] as $table) {
                $owner->table($table)->where('document_id', $later)->delete();
            }
            $owner->table('documents')->where('id', $later)->delete();
            $owner->table('documents')->where('id', $deleted)->update(['original_name' => 'Someone.pdf']);
        });
        foreach ($files as $id => $bytes) {
            $disk->put("{$this->tenantA->id}/{$id}", $bytes);
        }
        // One could have been set aside before the backup.
        app(DocumentStore::class)->setAside($this->tenantA->id, $later);
        $this->assertSame('clean', $this->describe($deleted)['state']);

        // Shown first, because the list could be a wrong one.
        $this->artisan('documents:delete-again')->expectsOutputToContain("would be deleted: {$this->tenantA->id}/{$deleted}")->assertFailed();
        $code = $this->shownCode();
        // For another list with as many documents, the code is another.
        foreach ([2, '2-00000000'] as $wrong) {
            $this->artisan('documents:delete-again', ['--confirm' => $wrong])->assertFailed();
        }
        // The copy of the list was cut off.
        $list = file_get_contents($this->list);
        file_put_contents($this->list, substr($list, 0, -2));
        $this->assertThrows(fn () => $this->artisan('documents:delete-again', ['--confirm' => $code])->run(), RuntimeException::class, 'is not complete');
        file_put_contents($this->list, $list);
        $this->assertTrue($this->hasFile($deleted));
        $before = count(array_keys($this->loggedEvents(), 'financial_document.contents_deleted'));
        $this->artisan('documents:delete-again', ['--confirm' => $code])->expectsOutputToContain('On the list: 2. Deleted again: 2.')->assertSuccessful();
        $this->assertSame($before + 2, count(array_keys($this->loggedEvents(), 'financial_document.contents_deleted')));
        $this->assertSame([false, true], array_map($this->hasFile(...), [$deleted, $kept]));
        $this->assertSame([], $disk->allFiles('.set-aside'));
        $this->assertSame(['deleted', 'deleted'], [$this->describe($deleted)['state'], $this->record($deleted)->original_name]);
        $this->artisan('documents:delete-again')->expectsOutputToContain('Deleted again: 0.')->assertSuccessful();
        $this->artisan('documents:check', ['--contents' => true])->expectsOutputToContain('Checked: 1. Problems: 0. Files without a record: 0.')->assertSuccessful();

        // A line that nobody can read could be a file that must go.
        file_put_contents($this->list, "damaged\n", FILE_APPEND);
        $this->assertThrows(fn () => $this->artisan('documents:delete-again')->run(), RuntimeException::class, 'is damaged');
    }

    public function test_one_file_does_not_stop_the_others_from_being_deleted_again(): void
    {
        $expense = $this->expense();
        $ids = [$this->clean($expense), $this->clean($expense)];
        sort($ids);
        array_map(fn (string $id) => app(DeletionList::class)->add($this->tenantA->id, $id), $ids);
        $store = app(DocumentStore::class);
        $this->app->instance(DocumentStore::class, $this->stuckStore($ids[0]));
        $this->artisan('documents:delete-again', ['--confirm' => $this->shownCode()])->expectsOutputToContain("not deleted: {$this->tenantA->id}/{$ids[0]}")->expectsOutputToContain('Deleted again: 1.')->assertFailed();
        $this->assertSame([true, false], array_map($this->hasFile(...), $ids));
        $this->app->instance(DocumentStore::class, $store);
        $this->artisan('documents:delete-again', ['--confirm' => $this->shownCode()])->expectsOutputToContain('Deleted again: 1.')->assertSuccessful();
        $this->assertFalse($this->hasFile($ids[0]));
    }

    public function test_the_list_names_a_file_before_it_goes(): void
    {
        $id = $this->clean($this->expense());
        $this->request($id)->assertOk();
        $this->confirm($id)->assertOk();
        $this->app->instance(DocumentStore::class, $store = new class(fn () => [app(DeletionList::class)->entries(), $this->describe($id)['state'], $this->rows('document_erasures') !== []]) extends DocumentStore
        {
            public array $before = [];

            public function __construct(private readonly \Closure $look) {}

            public function delete(string $tenantId, string $documentId): bool
            {
                $this->before[] = ($this->look)();

                return parent::delete($tenantId, $documentId);
            }
        });
        $this->erase(1);
        $this->assertSame([[[[$this->tenantA->id, $id]], 'deleted', true]], $store->before);
    }

    /** A limit for the size of files does what a full disk does. */
    public function test_a_full_disk_leaves_the_list_as_it_was(): void
    {
        $id = $this->clean($expense = $this->expense());
        $this->request($id)->assertOk();
        $this->confirm($id)->assertOk();
        // 1024 bytes are allowed.
        $list = str_repeat("\n", 974);
        app(DeletionList::class)->ensureUsable();
        $this->assertSame('', file_get_contents($this->list));
        file_put_contents($this->list, $list);
        $code = 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); config(["logging.default" => "null", "logging.channels.security.driver" => "null"]);
            try { $list = $app->make(App\Domain\Documents\DeletionList::class); '.'%s'.' echo "written"; } catch (RuntimeException $e) { echo $e->getMessage(); }';
        foreach (['$list->ensureUsable();', '$list->add("'.$this->tenantA->id.'", "'.$id.'");'] as $call) {
            $process = new Process(['bash', '-c', "trap '' XFSZ; ulimit -f 1; exec \"$@\"", 'bash', PHP_BINARY, '-r', str_replace('%s', $call, $code)], base_path(), ['APP_ENV' => 'testing', 'DOCUMENTS_DELETION_LIST' => $this->list], timeout: 20);
            $process->run();
            $this->assertStringContainsString('cannot be written', $process->getOutput().$process->getErrorOutput());
            clearstatcache();
            $this->assertSame($list, file_get_contents($this->list), $call);
        }
        // Nothing is final before there is room, so a hold still helps.
        $this->app->instance(DeletionList::class, new class extends DeletionList
        {
            public function ensureUsable(): void
            {
                throw new RuntimeException('full');
            }
        });
        $this->erase(0, isComplete: false);
        $this->assertSame([], $this->rows('document_erasures'));
        $this->hold($expense, true)->assertOk();
    }

    public function test_the_list_is_completed_from_the_database(): void
    {
        $id = $this->clean($this->expense());
        $this->request($id)->assertOk();
        $this->confirm($id)->assertOk();
        $this->erase(1);
        // Lost, or half of its line.
        foreach (['', substr(file_get_contents($this->list), 0, -2)] as $damaged) {
            file_put_contents($this->list, $damaged);
            $this->artisan('documents:check')->expectsOutputToContain("not listed: {$this->tenantA->id}/{$id}")->assertFailed();
            $this->erase(0);
            $this->assertSame([[$this->tenantA->id, $id]], app(DeletionList::class)->entries());
            $this->artisan('documents:check')->assertSuccessful();
        }
        $this->assertContains('document_deletion_list.half_line_removed', $this->loggedEvents());
        file_put_contents($this->list, "damaged\n");
        $this->erase(0, isComplete: false);
        $this->assertContains('document_deletion_list.unusable', $this->loggedEvents());
        $this->artisan('documents:check')->expectsOutputToContain('is damaged')->expectsOutputToContain('Problems: 1.')->assertFailed();
    }

    public function test_a_file_that_another_program_deleted_is_no_failure(): void
    {
        [$one, $two] = [$this->clean($expense = $this->expense()), $this->clean($expense)];
        $store = new class extends DocumentStore
        {
            public bool $isStuck = false;

            protected function unlink(string $path): bool
            {
                return $this->isStuck ? false : unlink($path) && false;
            }
        };
        $this->assertFalse($store->delete($this->tenantA->id, $one));
        $this->assertFalse($this->hasFile($one));
        $store->isStuck = true;
        $this->assertThrows(fn () => $store->delete($this->tenantA->id, $two), RuntimeException::class, 'could not be deleted');
    }

    public function test_a_file_that_goes_between_the_look_and_the_deletion_is_no_failure(): void
    {
        $id = $this->clean($this->expense());
        $store = new class extends DocumentStore
        {
            protected function unlink(string $path): bool
            {
                // PHP notices only what it deletes itself. Anything that looks at another file in between would hide that.
                exec('rm '.escapeshellarg($path));

                return parent::unlink($path);
            }
        };
        $this->assertFalse($store->delete($this->tenantA->id, $id));
        $this->assertTrue($store->isGone($this->tenantA->id, $id));
    }

    /** After a restore, the database may not know that such a file was found clean or put on hold since. */
    public function test_the_comparison_names_files_that_go_because_they_cannot_be_scanned(): void
    {
        $id = $this->uploading($expense = $this->expense())->json('id');
        $this->scan($id, 'unscannable');
        $path = "{$this->tenantA->id}/{$id}";
        $line = "the next run of documents:scan deletes (unscannable): {$path}";
        $output = function () {
            Artisan::call('documents:check');

            return Artisan::output();
        };
        $this->assertStringNotContainsString($line, $output());
        $this->ageScans($id, '8 days');
        $this->assertStringContainsString($line, $output());
        $this->hold($expense, true)->assertOk();
        $this->assertStringNotContainsString($line, $output());
        $this->hold($expense, false)->assertOk();
        $this->erase(1);
        $this->assertStringNotContainsString($line, $output());

        // Before the hold, it may have been deleted. If the hold came in time, the file must be there.
        $this->hold($expense, true)->assertOk();
        $this->assertStringContainsString('Checked: 0. Problems: 0.', $output());
        $this->owner()->transaction(function ($owner) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $owner->update("update financial_document_holds set created_at = created_at - interval '2 days'");
        });
        $this->assertStringContainsString("missing: {$path}", $output());
        // The first week counts as well.
        $this->hold($expense, false)->assertOk();
        $this->assertStringContainsString('Checked: 0. Problems: 0.', $output());
        $this->ageScans($id, '-5 days');
        $this->assertStringContainsString("missing: {$path}", $output());
    }

    /** Cannot delete one of the files. */
    private function stuckStore(string $stuck): DocumentStore
    {
        return new class($stuck) extends DocumentStore
        {
            public function __construct(private readonly string $stuck) {}

            public function delete(string $tenantId, string $documentId): bool
            {
                return $documentId === $this->stuck ? throw new RuntimeException('It cannot be deleted.') : parent::delete($tenantId, $documentId);
            }
        };
    }

    private function shownCode(): string
    {
        Artisan::call('documents:delete-again');
        $this->assertSame(1, preg_match('/--confirm=([0-9]+-[0-9a-f]{8})\./', Artisan::output(), $match));

        return $match[1];
    }

    public function test_records_are_compared_with_files(): void
    {
        $expense = $this->expense();
        [$good, $missing, $damaged] = [$this->clean($expense), $this->clean($expense), $this->clean($expense)];
        // Whose file is gone rightly, or may be.
        $infected = $this->uploading($expense)->json('id');
        $this->scan($infected, 'infected');
        $lateInfected = $this->clean($expense);
        $this->scan($lateInfected, 'infected');
        $this->artisan('documents:check', ['--contents' => true])->expectsOutputToContain('Checked: 4. Problems: 0. Files without a record: 0.')->assertSuccessful();

        $disk = Storage::disk(DocumentStore::DISK);
        $disk->delete(["{$this->tenantA->id}/{$missing}", "{$this->tenantA->id}/{$infected}"]);
        $disk->put("{$this->tenantA->id}/{$damaged}", 'x');
        app(DocumentStore::class)->write($this->tenantA->id, $stranger = (string) Str::uuid(), 'x');
        $this->artisan('documents:check')->expectsOutputToContain("missing: {$this->tenantA->id}/{$missing}")->expectsOutputToContain("without a record: {$this->tenantA->id}/{$stranger}")
            ->expectsOutputToContain('Checked: 4. Problems: 1. Files without a record: 1.')->assertFailed();
        $this->artisan('documents:check', ['--contents' => true])->expectsOutputToContain("damaged: {$this->tenantA->id}/{$damaged}")->expectsOutputToContain('Problems: 2.')->assertFailed();
        $this->assertContains('document_file.missing', $this->loggedEvents());

        // Another folder, or one restored without its hidden files. That says nothing about single files.
        $disk->delete('.key-test');
        $this->artisan('documents:check', ['--contents' => true])->expectsOutputToContain('.key-test')->assertFailed();
        $this->assertTrue($this->hasFile($good));
    }

    public function test_isolation_and_what_direct_sql_cannot_do(): void
    {
        $id = $this->clean($expense = $this->expense());
        $this->request($id)->assertOk();
        $this->confirm($id)->assertOk();
        $this->hold($expense, true)->assertOk();
        $this->hold($expense, false)->assertOk();
        $this->send($this->admin, 'POST', '/financial-document-periods', ['years' => 5])->assertCreated();
        $this->erase(1);

        foreach (self::TABLES as $table) {
            $this->assertNotEmpty($this->rows($table));
            $this->assertSame(0, $this->withDatabaseTenant($this->tenantB, fn () => DB::table($table)->count()), $table);
            $this->assertSame(0, DB::table($table)->count(), $table);
            foreach (['update', 'delete'] as $change) {
                $this->assertSqlState('42501', fn () => $this->inA(fn () => $change === 'update' ? DB::table($table)->update(['created_at' => now()]) : DB::table($table)->delete()));
            }
        }
        // Only the scanner's role says that a file is gone. It learns neither who decided nor why.
        $other = $this->clean($this->expense());
        $this->assertSqlState('42501', fn () => $this->inA(fn () => DB::table('document_erasures')->insert(['tenant_id' => $this->tenantA->id, 'document_id' => $other, 'kind' => 'listed'])));
        $this->assertSqlState('42501', fn () => $this->inA(fn () => DB::table('documents')->update(['original_name' => 'x'])));
        foreach (['actor_user_id', 'reason'] as $column) {
            $this->assertSqlState('42501', fn () => $this->asScanner(fn ($db) => $db->table('document_keeping_steps')->pluck($column)));
            $this->assertSqlState('42501', fn () => $this->asScanner(fn ($db) => $db->table('financial_document_holds')->pluck($column)));
        }
        $this->assertSqlState('42501', fn () => $this->asScanner(fn ($db) => $db->table('documents')->update(['original_name' => 'x'])));
        // Times are not chosen, and foreign organizations refused.
        $this->assertSqlState('42501', fn () => $this->stepDirectly($other, 'removed', $this->cashier, ['created_at' => now()->subYear()]));
        $this->assertSqlState(self::CHECK, fn () => $this->withDatabaseTenant($this->tenantB, fn () => DB::table('document_keeping_steps')->insert(['tenant_id' => $this->tenantB->id, 'document_id' => $other, 'step' => 'removed', 'actor_user_id' => $this->cashier->id])));
    }

    public function test_the_migration_can_be_undone_only_while_nothing_was_decided(): void
    {
        $migration = require database_path('migrations/2027_01_10_000001_keep_and_delete_documents.php');
        $default = DB::getDefaultConnection();
        $as = function (callable $callback) use ($default) {
            DB::setDefaultConnection('pgsql_owner');
            try {
                DB::transaction($callback(...));
            } finally {
                DB::setDefaultConnection($default);
            }
        };
        $refusal = function () use ($as, &$migration) {
            try {
                $as(fn () => $migration->down());
            } catch (QueryException $e) {
                return $e->getMessage();
            }

            return 'none';
        };
        // What the migrations before it refuse.
        $expense = $this->expense();
        $id = $this->clean($expense);
        $this->assertStringContainsString('_none_check', $refusal());
        $migration = require database_path('migrations/2027_01_11_000001_strengthen_the_keeping_of_documents.php');
        $this->assertStringContainsString('_none_check', $refusal());
        $migration = require database_path('migrations/2027_01_10_000001_keep_and_delete_documents.php');
        $this->send($this->admin, 'POST', '/financial-document-periods', ['years' => 5]);
        $this->assertStringContainsString('financial_document_periods_none_check', $refusal());
        $this->hold($expense, true);
        $this->hold($expense, false);
        $this->assertStringContainsString('financial_document_holds_none_check', $refusal());
        $this->remove($id)->assertOk();
        $this->assertStringContainsString('document_keeping_steps_none_check', $refusal());

        $this->owner()->statement('TRUNCATE tenants CASCADE');
        $as(function () use ($migration) {
            $before = $this->protections();
            $later = require database_path('migrations/2027_01_11_000001_strengthen_the_keeping_of_documents.php');
            $later->down();
            $between = $this->protections();
            $this->assertStringNotContainsString('may no longer do so', $between);
            $migration->down();
            $after = $this->protections();
            $this->assertStringNotContainsString('document_erasures', $after);
            $this->assertStringContainsString("'infected', 'unscannable'))", $after);
            $migration->up();
            $this->assertSame($between, $this->protections());
            $later->up();
            $this->assertSame($before, $this->protections());
        });
    }

    private function protections(): string
    {
        return json_encode([DB::select("select proname, prosrc from pg_proc where pronamespace = 'public'::regnamespace order by 1"),
            DB::select('select tgrelid::regclass::text, tgname, pg_get_triggerdef(oid) from pg_trigger where not tgisinternal order by 1, 2'),
            DB::select("select relname, reloptions::text, relacl::text from pg_class where relnamespace = 'public'::regnamespace order by 1"),
            DB::select("select attrelid::regclass::text, attname, attacl::text from pg_attribute where attacl is not null and attrelid::regclass::text like '%document%' order by 1, 2"),
            DB::select("select viewname, definition from pg_views where schemaname = 'public' order by 1"),
            DB::select("select conrelid::regclass::text, conname, pg_get_constraintdef(oid) from pg_constraint where connamespace = 'public'::regnamespace order by 1, 2")]);
    }

    /** The program that runs every minute. There is no scanner here, which must not matter. */
    private function erase(int $expected, bool $isComplete = true): void
    {
        $files = count(Storage::disk(DocumentStore::DISK)->allFiles($this->tenantA->id));
        $this->assertSame($isComplete ? 0 : 1, Artisan::call('documents:scan'), Artisan::output());
        $this->assertSame($expected, $files - count(Storage::disk(DocumentStore::DISK)->allFiles($this->tenantA->id)));
    }

    private function person(string $name, array $permissions): User
    {
        return tap($this->createUser($this->tenantA, "{$name}@a.test", $permissions, ['A1']), fn (User $user) => $this->assignTo($this->box, $user));
    }

    private function expense(): FinancialTransaction
    {
        return $this->recorded('expense', $this->box, 50, [], $this->cashier);
    }

    private function rule(): void
    {
        $this->send($this->admin, 'POST', '/financial-document-rules', ['kind' => 'expense', 'amount_from' => 0, 'mode' => 'before_posting'])->assertCreated();
    }

    private function uploading(FinancialTransaction $transaction, ?string $contents = null, ?User $uploader = null): TestResponse
    {
        return $this->send($uploader ?? $this->cashier, 'POST', "/financial-transactions/{$transaction->id}/documents", [
            'file' => UploadedFile::fake()->createWithContent('Someone.pdf', $this->pdf($contents ?? Str::random())), 'client_reference' => (string) Str::uuid(),
        ]);
    }

    private function clean(FinancialTransaction $transaction, ?string $contents = null, ?User $uploader = null): string
    {
        return tap($this->uploading($transaction, $contents, $uploader)->assertCreated()->json('id'), fn (string $id) => $this->scan($id));
    }

    private function scan(string $id, string $result = 'clean'): void
    {
        $this->asScanner(fn ($db) => $db->table('document_scans')->insert([
            'tenant_id' => $this->tenantA->id, 'document_id' => $id, 'result' => $result, 'sha256' => $db->table('documents')->where('id', $id)->value('sha256'),
            'finding' => $result === 'infected' ? 'Invented.Finding' : null, 'scanner' => 'Invented 1', 'signatures_at' => now()->subHour(),
        ]));
    }

    private function asScanner(callable $callback): mixed
    {
        return DB::connection('pgsql_scanner')->transaction(function ($db) use ($callback) {
            $db->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);

            return $callback($db);
        });
    }

    private function accept(string $id): TestResponse
    {
        $version = $this->inA(fn () => DB::table('document_evidence as e')->join('financial_transactions as t', 't.id', 'e.financial_transaction_id')->where('document_id', $id)->value('version'));

        return $this->send($this->first, 'POST', "/financial-documents/{$id}/accept", ['version' => $version]);
    }

    private function posting(FinancialTransaction $transaction): TestResponse
    {
        return $this->send($this->admin, 'POST', "/financial-transactions/{$transaction->id}/post", ['version' => $this->fresh($transaction)->version]);
    }

    private function remove(string $id, ?User $user = null): TestResponse
    {
        return $this->send($user ?? $this->cashier, 'POST', "/financial-documents/{$id}/remove");
    }

    private function bringBack(string $id): TestResponse
    {
        return $this->send($this->cashier, 'POST', "/financial-documents/{$id}/restore");
    }

    private function request(string $id, array $values = [], ?User $user = null): TestResponse
    {
        return $this->send($user ?? $this->first, 'POST', "/financial-documents/{$id}/deletion", ['ground' => 'must_not_be_here', 'reason' => 'Invented reason', ...$values]);
    }

    private function confirm(string $id, ?User $user = null, ?string $request = null): TestResponse
    {
        return $this->send($user ?? $this->second, 'POST', "/financial-documents/{$id}/deletion/confirm", ['request_id' => $request ?? $this->openRequest($id)]);
    }

    private function openRequest(string $id): ?string
    {
        return $this->inA(fn () => DB::table('document_keeping')->where('document_id', $id)->value('request_id'));
    }

    private function hold(FinancialTransaction $transaction, bool $isOnHold, ?User $user = null): TestResponse
    {
        return $this->send($user ?? $this->admin, 'POST', "/financial-transactions/{$transaction->id}/document-hold", ['is_on_hold' => $isOnHold, 'reason' => 'Audit']);
    }

    private function due(): array
    {
        return $this->send($this->first, 'GET', '/financial-documents/past-period')->assertOk()->json('data');
    }

    private function missing(): array
    {
        return $this->send($this->first, 'GET', '/financial-documents/missing')->assertOk()->json('data');
    }

    private function describe(string $id, ?User $user = null): array
    {
        $transaction = $this->inA(fn () => DB::table('financial_transaction_documents')->where('document_id', $id)->value('financial_transaction_id'));

        return collect($this->send($user ?? $this->first, 'GET', "/financial-transactions/{$transaction}/documents")->assertOk()->json())->firstWhere('id', $id);
    }

    /** @return list<string> */
    private function rows(string $table): array
    {
        return $this->inA(fn () => DB::table($table)->get()->all());
    }

    private function rowsOf(FinancialTransaction $transaction): array
    {
        return $this->inA(fn () => DB::table('financial_transaction_documents')->where('financial_transaction_id', $transaction->id)->pluck('document_id')->all());
    }

    private function record(string $id): object
    {
        return $this->inA(fn () => DB::table('documents')->find($id));
    }

    private function hasFile(string $id): bool
    {
        return app(DocumentStore::class)->exists($this->tenantA->id, $id);
    }

    private function documentOf(FinancialTransaction $transaction): void
    {
        [$own, $id] = [['tenant_id' => $this->tenantA->id], (string) Str::uuid()];
        DB::table('documents')->insert([...$own, 'id' => $id, 'storage' => 'local', 'encryption_key' => 'test', 'original_name' => 'x.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => 5, 'sha256' => str_repeat('a', 64), 'client_reference' => (string) Str::uuid(), 'uploaded_by_user_id' => $this->cashier->id]);
        DB::table('financial_transaction_documents')->insert([...$own, 'document_id' => $id, 'financial_transaction_id' => $transaction->id]);
    }

    private function newStep(string $id, string $step, User $by, array $values = []): array
    {
        return ['tenant_id' => $this->tenantA->id, 'document_id' => $id, 'step' => $step, 'actor_user_id' => $by->id, ...$values];
    }

    /** As the application's role, without its services. */
    private function stepDirectly(string $id, string $step, User $by, array $values = []): void
    {
        $this->inA(fn () => DB::table('document_keeping_steps')->insert($this->newStep($id, $step, $by, $values)));
    }

    private function newHold(FinancialTransaction $transaction, string $step, User $by): array
    {
        return ['tenant_id' => $this->tenantA->id, 'financial_transaction_id' => $transaction->id, 'step' => $step, 'reason' => 'x', 'actor_user_id' => $by->id];
    }

    private function holdDirectly(FinancialTransaction $transaction, string $step, User $by): void
    {
        $this->inA(fn () => DB::table('financial_document_holds')->insert($this->newHold($transaction, $step, $by)));
    }

    private function periodDirectly(int $years, ?User $by = null): void
    {
        $this->inA(fn () => DB::table('financial_document_periods')->insert(['tenant_id' => $this->tenantA->id, 'years' => $years, 'created_by_user_id' => ($by ?? $this->admin)->id]));
    }

    private function eraseDirectly(string $id, string $kind): void
    {
        $this->asScanner(fn ($db) => $db->affectingStatement('insert into document_erasures (tenant_id, document_id, kind) values (?, ?, ?)', [$this->tenantA->id, $id, $kind]));
    }

    private function ageScans(string $id, string $interval): void
    {
        $this->owner()->transaction(function ($owner) use ($id, $interval) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $owner->update('update document_scans set scanned_at = scanned_at - ?::interval, signatures_at = signatures_at - ?::interval where document_id = ?', [$interval, $interval, $id]);
        });
    }

    private function ageSteps(string $id, string $interval): void
    {
        $this->owner()->transaction(function ($owner) use ($id, $interval) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $owner->update('update document_keeping_steps set created_at = created_at - ?::interval where document_id = ?', [$interval, $id]);
        });
    }

    /** Lets years pass for something that nobody could change. */
    private function date(FinancialTransaction $transaction, string $date): void
    {
        $this->withoutTriggers(fn ($owner) => $owner->table('financial_transactions')->where('id', $transaction->id)->update(['transaction_date' => $date]));
    }

    private function withoutTriggers(callable $callback): void
    {
        $this->owner()->transaction(function ($owner) use ($callback) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $owner->statement('ALTER TABLE financial_transactions DISABLE TRIGGER USER');
            $callback($owner);
            $owner->statement('ALTER TABLE financial_transactions ENABLE TRIGGER USER');
        });
    }

    private function inA(callable $callback): mixed
    {
        return $this->withDatabaseTenant($this->tenantA, $callback(...));
    }
}
