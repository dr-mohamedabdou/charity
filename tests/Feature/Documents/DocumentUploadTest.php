<?php

namespace Tests\Feature\Documents;

use App\Domain\Documents\DocumentStore;
use App\Domain\Documents\Services\DocumentService;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Identity\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Finance\FinanceTestCase;
use Tests\Feature\RunsConcurrently;

/** Through the real route. */
class DocumentUploadTest extends FinanceTestCase
{
    use InventedFiles, RunsConcurrently;

    private FinancialAccount $box;

    private string $transaction;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(DocumentStore::DISK);
        config(['documents.key' => 'test:'.base64_encode(str_repeat('k', 32)), 'documents.max_disk_usage' => 100]);
        $this->box = $this->account('BOX');
        $this->transaction = $this->recorded('income', $this->box, 25)->id;
    }

    public function test_a_file_is_kept_encrypted_and_waits(): void
    {
        $response = $this->upload($this->pdf('Invented contents'), 'Rent of Mona.pdf')->assertCreated()
            ->assertJson(['state' => 'waiting', 'mime_type' => 'application/pdf', 'is_sensitive' => true, 'original_name' => 'Rent of Mona.pdf', 'uploaded_by_user_id' => $this->admin->id]);
        foreach (['sha256', 'storage', 'encryption_key', 'client_reference', 'tenant_id'] as $internal) {
            $response->assertJsonMissingPath($internal);
        }

        $id = $response->json('id');
        [$path] = $this->files();
        $this->assertSame("{$this->tenantA->id}/{$id}", $path);
        $this->assertStringNotContainsString('Invented contents', Storage::disk(DocumentStore::DISK)->get($path));
        $row = $this->rows('documents')[0];
        $this->assertStringContainsString('Invented contents', app(DocumentStore::class)->read($this->tenantA->id, $id, $row->encryption_key, $row->sha256));
        $this->assertSame($this->transaction, $this->rows('financial_transaction_documents')[0]->financial_transaction_id);
        $this->assertSame(['uploaded', $this->admin->id], [$this->rows('document_events')[0]->event, $this->rows('document_events')[0]->actor_user_id]);

        $this->assertContains('financial_document.uploaded', $this->loggedEvents());
        $this->assertStringNotContainsString('Mona', json_encode($this->securityLog->getRecords()));
    }

    public function test_it_needs_both_permissions_and_an_account_of_the_transaction(): void
    {
        $both = ['financial_transactions.view', 'financial_documents.upload'];
        $cashier = $this->createUser($this->tenantA, 'cashier@a.test', $both, ['A1']);
        $this->upload(user: $cashier)->assertForbidden();
        $this->assignTo($this->box, $cashier);
        // The name often names a person, so it needs its own permission.
        $this->upload(user: $cashier)->assertCreated()->assertJsonMissingPath('original_name');

        foreach ($both as $i => $permission) {
            $only = $this->createUser($this->tenantA, "only{$i}@a.test", [$permission, 'financial_accounts.oversee'], ['A1']);
            $this->upload(user: $only)->assertForbidden();
            // Also without the route.
            $this->assertThrows(fn () => $this->act(DocumentService::class, 'upload', $only, $this->asTenant($this->tenantA, fn () => FinancialTransaction::findOrFail($this->transaction)), []), AuthorizationException::class);
        }
        $elsewhere = $this->createUser($this->tenantA, 'elsewhere@a.test', [...$both, 'financial_accounts.oversee'], ['A2']);
        $this->upload(user: $elsewhere)->assertForbidden();
        // One side of a transfer is enough to see it, and so to add to it.
        $transfer = $this->send($this->admin, 'POST', '/financial-transfers', $this->transfer($this->box, $this->account('A2', ['branch_id' => $this->branches['A2']]), 1))->assertCreated()->json('id');
        $this->upload(user: $elsewhere, transaction: $transfer)->assertCreated();
        $this->assertCount(2, $this->files());
    }

    public function test_drafts_and_posted_transactions_accept_documents_but_not_cancelled_ones(): void
    {
        $this->send($this->poster, 'POST', "/financial-transactions/{$this->transaction}/post", ['version' => 1])->assertOk();
        $before = $this->rows('financial_transactions');
        $this->upload()->assertCreated();
        $this->assertEquals($before, $this->rows('financial_transactions'));

        $cancelled = $this->recorded('income', $this->box, 1);
        $this->act(TransactionService::class, 'cancel', $this->admin, $cancelled);
        $this->upload(transaction: $cancelled->id)->assertJsonValidationErrors('status');
        $this->assertCount(1, $this->files());
    }

    public function test_what_is_refused_leaves_nothing(): void
    {
        foreach ([
            ['<html></html>', 'x.pdf'], [$this->pdf(), 'x.exe'], [$this->pdf('/Encrypt 5 0 R'), 'x.pdf'], [substr($this->png(), 0, -4), 'x.png'],
            [$this->pdf(str_repeat('x', 10 * 1024 * 1024)), 'x.pdf'], ['', 'x.pdf'], [$this->pdf(), "\xFF.pdf"], [$this->pdf(), str_repeat('n', 252).'.pdf'],
        ] as [$bytes, $name]) {
            $this->upload($bytes, $name)->assertJsonValidationErrors('file');
        }
        $path = "/financial-transactions/{$this->transaction}/documents";
        $this->send($this->admin, 'POST', $path, ['client_reference' => (string) Str::uuid()])->assertJsonValidationErrors('file');
        $this->send($this->admin, 'POST', $path, ['file' => 'text', 'client_reference' => (string) Str::uuid()])->assertJsonValidationErrors('file');
        $this->upload(reference: 'x')->assertJsonValidationErrors('client_reference');

        config(['documents.max_disk_usage' => 0]);
        $this->upload()->assertJsonValidationErrors('file');
        $this->assertSame([[], []], [$this->files(), $this->rows('documents')]);
    }

    public function test_a_draft_cannot_be_cancelled_during_an_upload(): void
    {
        // Another session is cancelling it, and has not finished yet.
        $other = $this->connect();
        pg_query_params($other, 'update financial_transactions set version = version + 1 where id = $1', [$this->transaction]) ?: $this->fail(pg_last_error($other));
        try {
            $this->assertSqlState('55P03', fn () => $this->asTenant($this->tenantA, function () {
                DB::statement("set local lock_timeout = '200ms'");
                app(DocumentService::class)->upload($this->admin, FinancialTransaction::findOrFail($this->transaction), [
                    'file' => UploadedFile::fake()->createWithContent('x.pdf', $this->pdf()), 'client_reference' => (string) Str::uuid(),
                ]);
            }));
        } finally {
            pg_close(array_pop($this->connections));
        }
        $this->assertSame([], $this->files());
    }

    public function test_names_cannot_become_paths_or_mislead(): void
    {
        $names = ['../../x.pdf' => 'x.pdf', "a\u{202E}gpj.pdf" => 'agpj.pdf', "a\nb\0.pdf" => 'ab.pdf', 'إيصال الكهرباء.pdf' => 'إيصال الكهرباء.pdf', '<b>.pdf' => '<b>.pdf'];
        foreach ($names as $sent => $saved) {
            $this->upload(name: (string) $sent)->assertCreated()->assertJson(['original_name' => $saved]);
        }
        foreach ($this->files() as $path) {
            $this->assertMatchesRegularExpression('~^[0-9a-f-]{36}/[0-9a-f-]{36}$~', $path);
        }
    }

    public function test_sent_twice_it_is_saved_once_and_ten_are_the_limit(): void
    {
        $reference = (string) Str::uuid();
        $this->upload(reference: $reference)->assertCreated();
        $this->upload(reference: $reference)->assertJsonValidationErrors('client_reference');
        $this->assertCount(1, $this->files());

        for ($i = 1; $i < 10; $i++) {
            $this->upload()->assertCreated();
        }
        $this->upload()->assertJsonValidationErrors('file');
        $this->assertCount(10, $this->files());
    }

    public function test_a_file_without_its_record_is_removed(): void
    {
        // PostgreSQL refuses the record after the file was written.
        $this->owner()->statement("CREATE FUNCTION refuse_in_test() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE unique_violation; END'");
        $this->owner()->statement('CREATE TRIGGER refuse_in_test BEFORE INSERT ON document_events FOR EACH ROW EXECUTE FUNCTION refuse_in_test()');
        try {
            $this->upload()->assertJsonValidationErrors('client_reference');
        } finally {
            $this->owner()->statement('DROP FUNCTION refuse_in_test() CASCADE');
        }
        $this->assertSame([[], []], [$this->files(), $this->rows('documents')]);
    }

    public function test_uploads_are_limited_for_each_person_and_organization(): void
    {
        // Refused ones do not use up what the organization may save, or anyone could stop the others.
        $outsider = $this->createUser($this->tenantA, 'outsider@a.test');
        $this->upload(user: $outsider)->assertForbidden();
        $this->upload('wrong')->assertUnprocessable();
        $limit = "documents-saved|{$this->tenantA->id}";
        $this->assertSame(0, RateLimiter::attempts($limit));
        $this->upload()->assertCreated();
        $this->assertSame([1, true], [RateLimiter::attempts($limit), RateLimiter::availableIn($limit) > 3500]);
        RateLimiter::increment($limit, 3600, 598);
        $this->upload()->assertCreated();
        $this->upload()->assertTooManyRequests()->assertHeader('Retry-After');
        $this->upload(user: $outsider)->assertForbidden();
        RateLimiter::clear($limit);
        $this->travel(61)->seconds();

        for ($i = 0; $i < 30; $i++) {
            $this->upload('wrong')->assertUnprocessable();
        }
        $this->upload('wrong')->assertTooManyRequests();
    }

    public function test_administrators_see_whether_files_wait_in_vain(): void
    {
        $status = fn () => $this->send($this->admin, 'GET', '/financial-documents/scanning')->assertOk();
        $status()->assertExactJson(['waiting' => 0, 'waiting_since' => null, 'is_delayed' => false, 'gave_up' => 0, 'infected' => 0, 'blocked' => []]);
        $id = $this->upload()->assertCreated()->json('id');
        $status()->assertJson(['waiting' => 1, 'is_delayed' => false]);

        // Dated by PostgreSQL, so only the owner can pretend. The table is protected against that as well.
        $this->owner()->transaction(function ($database) use ($id) {
            $database->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $database->update("update documents set created_at = now() - interval '16 minutes' where id = ?", [$id]);
        });
        $status()->assertJson(['waiting' => 1, 'is_delayed' => true]);

        $local = $this->createUser($this->tenantA, 'local@a.test', ['financial_documents.manage_rules'], ['A1', 'A2']);
        $this->send($local, 'GET', '/financial-documents/scanning')->assertForbidden();
    }

    private function upload(?string $contents = null, string $name = 'x.pdf', ?User $user = null, ?string $transaction = null, ?string $reference = null): TestResponse
    {
        return $this->send($user ?? $this->admin, 'POST', '/financial-transactions/'.($transaction ?? $this->transaction).'/documents', [
            'file' => UploadedFile::fake()->createWithContent($name, $contents ?? $this->pdf()), 'client_reference' => $reference ?? (string) Str::uuid(),
        ]);
    }

    /** @return list<string> */
    private function files(): array
    {
        return array_values(array_filter(Storage::disk(DocumentStore::DISK)->allFiles(), fn ($path) => ! str_starts_with($path, '.')));
    }

    private function rows(string $table): array
    {
        return $this->withDatabaseTenant($this->tenantA, fn () => DB::table($table)->get()->all());
    }
}
