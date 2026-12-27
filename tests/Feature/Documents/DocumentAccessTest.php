<?php

namespace Tests\Feature\Documents;

use App\Domain\Documents\DocumentStore;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\ClosingService;
use App\Domain\Identity\Models\User;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Finance\FinanceTestCase;
use Tests\Feature\RunsConcurrently;

/** Lists, downloads, sensitivity and history, through the real routes. */
class DocumentAccessTest extends FinanceTestCase
{
    use InventedFiles, RunsConcurrently;

    private const CHECK = '23514';

    private const VIEW = ['financial_transactions.view', 'financial_documents.view'];

    private const SENSITIVE = [...self::VIEW, 'financial_documents.view_sensitive'];

    private FinancialAccount $box;

    private string $transaction;

    private User $manager;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        // Scans and marks are dated by PostgreSQL.
        $this->travelBack();
        Storage::fake(DocumentStore::DISK);
        config(['documents.key' => 'test:'.base64_encode(str_repeat('k', 32)), 'documents.max_disk_usage' => 100]);
        $this->box = $this->account('BOX');
        $this->transaction = $this->recorded('income', $this->box, 25)->id;
        $this->manager = $this->person('manager', self::SENSITIVE);
        $this->cashier = $this->person('cashier', [...self::VIEW, 'financial_documents.upload']);
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            pg_close($connection);
        }
        DB::disconnect('pgsql_scanner');

        parent::tearDown();
    }

    public function test_a_clean_document_is_sent_as_a_download_and_recorded(): void
    {
        $id = $this->upload($this->pdf('Invented contents'), 'Rent of Mona.pdf');
        $this->scan($id);
        $response = $this->download($id, $this->manager)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox")->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->assertHeader('Content-Disposition', 'attachment; filename=document-'.substr($id, 0, 8).".pdf; filename*=utf-8''Rent%20of%20Mona.pdf");
        $this->assertSame($this->pdf('Invented contents'), $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));

        $this->assertSame([['uploaded', $this->admin->id], ['downloaded', $this->manager->id]], $this->events($id));
        $this->assertContains('financial_document.downloaded', $this->loggedEvents());
        $this->assertStringNotContainsString('Mona', json_encode($this->securityLog->getRecords()));

        // A name that old browsers cannot read has a second form.
        $arabic = $this->upload($this->png(), 'إيصال.png');
        $this->scan($arabic);
        $this->assertSame('attachment; filename=document-'.substr($arabic, 0, 8).".png; filename*=utf-8''".rawurlencode('إيصال.png'),
            $this->download($arabic, $this->manager)->assertHeader('Content-Type', 'image/png')->headers->get('Content-Disposition'));
    }

    public function test_only_clean_files_are_opened(): void
    {
        $id = $this->upload();
        $refused = fn (string $because) => $this->assertStringContainsString($because, $this->download($id, $this->manager)->assertConflict()->json('message'));
        $refused('not been scanned');
        $this->scan($id, 'failed');
        $refused('not been scanned');
        $this->scan($id, 'unscannable');
        $refused('cannot be scanned');
        $this->assertFalse($this->list($this->manager)[0]['can_download']);
        $this->scan($id);
        $this->download($id, $this->manager)->assertOk();
        $this->assertTrue($this->list($this->manager)[0]['can_download']);
        // Found later: blocked for everyone, although the file is still there.
        $this->scan($id, 'infected');
        $refused('found something');
        $this->download($id, $this->admin)->assertConflict();
        $this->assertCount(1, $this->files());
        $this->assertSame(['uploaded', 'download_refused', 'download_refused', 'download_refused', 'downloaded', 'download_refused', 'download_refused'], array_column($this->events($id), 0));

        $this->send($this->admin, 'GET', '/financial-documents/scanning')->assertJson(['infected' => 1, 'blocked' => [
            ['id' => $id, 'financial_transaction_id' => $this->transaction, 'state' => 'infected', 'was_clean' => true],
        ]])->assertJsonCount(1, 'blocked');
        // Also for direct SQL as the application's role.
        $this->assertSqlState(self::CHECK, fn () => $this->event($id, 'downloaded', $this->manager));
    }

    /** The scan is saved between the application's own check and the record of the download. */
    public function test_a_finding_at_the_last_moment_stops_the_download(): void
    {
        $id = $this->upload();
        $this->scan($id);
        $this->app->instance(DocumentStore::class, $store = new class extends DocumentStore
        {
            public ?Closure $then = null;

            public function read(string $tenantId, string $documentId, string $keyName, string $sha256): string
            {
                return tap(parent::read($tenantId, $documentId, $keyName, $sha256), $this->then);
            }
        });
        $store->then = fn () => $this->scan($id, 'infected');
        $this->assertStringContainsString('found something', $this->download($id, $this->manager)->assertConflict()->json('message'));
        $this->assertSame(['uploaded', 'download_refused'], array_column($this->events($id), 0));
    }

    public function test_every_permission_the_branch_and_the_account_are_needed(): void
    {
        $id = $this->upload();
        $this->scan($id);
        $list = "/financial-transactions/{$this->transaction}/documents";
        $people = [
            'no transactions' => $this->person('p1', ['financial_documents.view', 'financial_documents.view_sensitive']),
            'no documents' => $this->person('p2', ['financial_transactions.view', 'financial_documents.view_sensitive']),
            // Even whoever oversees all accounts there.
            'other branch' => $this->createUser($this->tenantA, 'p3@a.test', [...self::SENSITIVE, 'financial_accounts.oversee'], ['A2']),
            'no account' => $this->createUser($this->tenantA, 'p4@a.test', self::SENSITIVE, ['A1']),
        ];
        foreach ($people as $why => $person) {
            $this->send($person, 'GET', $list)->assertForbidden();
            $this->send($person, 'GET', "/financial-documents/{$id}/history")->assertForbidden();
            $this->send($person, 'POST', "/financial-documents/{$id}/sensitivity", ['is_sensitive' => false])->assertForbidden();
            $this->download($id, $person)->assertForbidden();
            $this->assertSame(['download_refused', $person->id], last($this->events($id)), $why);
        }
        // An assignment is enough, and without it, it ends.
        $assignment = $this->assignTo($this->box, $people['no account']);
        $this->download($id, $people['no account'])->assertOk();
        $this->act(AccountService::class, 'endAssignment', $this->admin, $assignment);
        $this->download($id, $people['no account'])->assertForbidden();

        // For another organization there is no such document.
        $foreign = $this->createAdministrator($this->tenantB, 'admin@b.test');
        $before = $this->events($id);
        foreach (['GET' => [$list, "/financial-documents/{$id}/download", "/financial-documents/{$id}/history"], 'POST' => ["/financial-documents/{$id}/sensitivity"]] as $method => $uris) {
            foreach ($uris as $uri) {
                $this->flushSession();
                $this->app['auth']->forgetGuards();
                $this->actingAs($foreign)->json($method, "http://charity-b.charity.test{$uri}", ['is_sensitive' => false])->assertNotFound();
            }
        }
        $this->assertSame($before, $this->events($id));
    }

    public function test_sensitive_ones_need_their_own_permission_even_from_the_uploader(): void
    {
        $id = $this->upload(name: 'Mona.pdf', user: $this->cashier);
        $this->scan($id);
        $this->assertSame([true, false, false], [$this->list($this->cashier)[0]['is_sensitive'], $this->list($this->cashier)[0]['can_download'], isset($this->list($this->cashier)[0]['original_name'])]);
        $this->assertSame('Mona.pdf', $this->list($this->manager)[0]['original_name']);
        $this->download($id, $this->cashier)->assertForbidden();
        $this->send($this->cashier, 'GET', "/financial-documents/{$id}/history")->assertForbidden();
        $this->mark($id, false, $this->cashier)->assertForbidden();

        $this->mark($id, false, $this->manager)->assertOk()->assertJson(['is_sensitive' => false]);
        $this->mark($id, false, $this->manager)->assertOk();
        // The name may still tell who it is about.
        $this->download($id, $this->cashier)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=document-'.substr($id, 0, 8).'.pdf');
        $this->assertArrayNotHasKey('original_name', $this->list($this->cashier)[0]);

        $this->mark($id, true, $this->manager)->assertOk()->assertJson(['is_sensitive' => true]);
        $this->download($id, $this->cashier)->assertForbidden();
        $this->mark($id, false, $this->admin)->assertOk();
        $this->download($id, $this->cashier)->assertOk();
        $this->assertSame(['marked_ordinary', 'marked_sensitive', 'marked_ordinary'], array_values(array_filter(array_column($this->events($id), 0), fn ($event) => str_starts_with($event, 'marked'))));
        $this->mark($id, 'x', $this->manager)->assertJsonValidationErrors('is_sensitive');
        $this->mark($id, null, $this->manager)->assertJsonValidationErrors('is_sensitive');
    }

    public function test_someone_else_decides_that_a_document_is_ordinary(): void
    {
        $id = $this->upload();
        $this->mark($id, false, $this->admin)->assertJsonValidationErrors('is_sensitive');
        $this->assertSqlState(self::CHECK, fn () => $this->event($id, 'marked_ordinary', $this->admin));
        $this->assertSqlState(self::CHECK, fn () => $this->event($id, 'marked_sensitive', $this->manager));
        $this->event($id, 'marked_ordinary', $this->manager);
        $this->assertSqlState(self::CHECK, fn () => $this->event($id, 'marked_ordinary', $this->manager));
        // The uploader may always be more careful.
        $this->mark($id, true, $this->admin)->assertOk();
    }

    public function test_two_decisions_at_once_follow_each_other(): void
    {
        $id = $this->upload();
        $other = $this->connect();
        try {
            $insert = 'insert into document_events (tenant_id, document_id, event, actor_user_id) values ($1, $2, $3, $4)';
            pg_query_params($other, $insert, [$this->tenantA->id, $id, 'marked_ordinary', $this->manager->id]);
            $this->assertSqlState('55P03', fn () => $this->withDatabaseTenant($this->tenantA, function () use ($id) {
                DB::statement("set local lock_timeout = '300ms'");
                DB::table('document_events')->insert(['tenant_id' => $this->tenantA->id, 'document_id' => $id, 'event' => 'marked_ordinary', 'actor_user_id' => $this->manager->id]);
            }));
            // At a stricter level PostgreSQL would not see what the other one saved.
            pg_query($other, 'rollback');
            pg_query($other, 'begin isolation level repeatable read');
            pg_query_params($other, "select set_config('app.current_tenant_id', $1, true)", [$this->tenantA->id]);
            $this->assertFalse(@pg_query_params($other, $insert, [$this->tenantA->id, $id, 'marked_ordinary', $this->manager->id]));
            $this->assertStringContainsString('READ COMMITTED', pg_last_error($other));
        } finally {
            pg_close(array_pop($this->connections));
        }
    }

    public function test_without_a_record_nothing_is_sent(): void
    {
        $id = $this->upload($this->pdf('Invented contents'));
        $this->scan($id);
        $this->owner()->statement("CREATE FUNCTION refuse_in_test() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''broken''; END'");
        // Only at the commit, when the response is ready already.
        $this->owner()->statement('CREATE CONSTRAINT TRIGGER refuse_in_test AFTER INSERT ON document_events DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION refuse_in_test()');
        try {
            $this->assertStringNotContainsString('Invented contents', $this->download($id, $this->manager)->assertServerError()->getContent());
        } finally {
            $this->owner()->statement('DROP FUNCTION refuse_in_test() CASCADE');
        }
        $this->assertNotContains('financial_document.downloaded', $this->loggedEvents());
    }

    public function test_a_changed_or_missing_file_is_not_sent(): void
    {
        $id = $this->upload();
        $this->scan($id);
        [$path] = $this->files();
        $disk = Storage::disk(DocumentStore::DISK);
        chmod($disk->path($path), 0600);
        $disk->put($path, strrev($disk->get($path)));
        $this->download($id, $this->manager)->assertServerError();
        $disk->delete($path);
        $this->download($id, $this->manager)->assertServerError();
        $this->assertCount(2, array_keys($this->loggedEvents(), 'financial_document.unreadable'));
        $this->assertSame(['uploaded'], array_column($this->events($id), 0));
    }

    public function test_the_list_shows_what_was_added_after_closing(): void
    {
        $early = $this->upload();
        $this->postDraft($this->asTenant($this->tenantA, fn () => FinancialTransaction::findOrFail($this->transaction)), $this->admin);
        $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => now()->subDay()->toDateString()]);
        $late = $this->upload();
        $this->assertSame([[$early, false], [$late, true]], array_map(fn ($document) => [$document['id'], $document['is_added_after_closing']], $this->list($this->manager)));
        foreach (['sha256', 'storage', 'encryption_key', 'client_reference', 'tenant_id'] as $internal) {
            $this->assertArrayNotHasKey($internal, $this->list($this->manager)[0]);
        }

        $other = $this->recorded('income', $this->box, 5, ['transaction_date' => now()->toDateString()])->id;
        $this->send($this->manager, 'GET', "/financial-transactions/{$other}/documents")->assertExactJson([]);
    }

    public function test_the_history_shows_people_and_scans(): void
    {
        $id = $this->upload();
        $this->scan($id);
        $this->download($id, $this->manager);
        $this->scan($id, 'infected');
        $history = $this->send($this->manager, 'GET', "/financial-documents/{$id}/history")->assertOk();
        $this->assertSame([['scanned', 'infected', 'Invented.Finding', null], ['downloaded', null, null, $this->manager->id], ['scanned', 'clean', null, null], ['uploaded', null, null, $this->admin->id]],
            array_map(fn ($entry) => [$entry['event'], $entry['result'], $entry['finding'], $entry['actor_user_id']], $history->json('data')));
    }

    public function test_downloads_are_limited_for_each_person(): void
    {
        $id = $this->upload();
        for ($i = 0; $i < 60; $i++) {
            $this->download($id, $this->manager)->assertConflict();
        }
        $this->download($id, $this->manager)->assertTooManyRequests();
        $this->download($id, $this->admin)->assertConflict();
    }

    public function test_the_migration_can_be_undone_only_without_documents(): void
    {
        $id = $this->upload();
        $migration = require database_path('migrations/2027_01_06_000001_open_documents.php');
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_owner');
        try {
            $this->assertSqlState(self::CHECK, fn () => DB::transaction(fn () => $migration->down()));
            DB::statement('TRUNCATE tenants CASCADE');
            DB::beginTransaction();
            $migration->down();
            $migration->up();
            DB::rollBack();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    /** Someone assigned to the cashbox. */
    private function person(string $name, array $permissions): User
    {
        $user = $this->createUser($this->tenantA, "{$name}@a.test", $permissions, ['A1']);
        $this->assignTo($this->box, $user);

        return $user;
    }

    private function upload(?string $contents = null, string $name = 'x.pdf', ?User $user = null): string
    {
        return $this->send($user ?? $this->admin, 'POST', "/financial-transactions/{$this->transaction}/documents", [
            'file' => UploadedFile::fake()->createWithContent($name, $contents ?? $this->pdf()), 'client_reference' => (string) Str::uuid(),
        ])->assertCreated()->json('id');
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

    private function download(string $id, User $user): TestResponse
    {
        return $this->send($user, 'GET', "/financial-documents/{$id}/download");
    }

    private function mark(string $id, mixed $isSensitive, User $user): TestResponse
    {
        return $this->send($user, 'POST', "/financial-documents/{$id}/sensitivity", ['is_sensitive' => $isSensitive]);
    }

    private function list(User $user): array
    {
        return $this->send($user, 'GET', "/financial-transactions/{$this->transaction}/documents")->assertOk()->json();
    }

    /** Directly, as the application's role. */
    private function event(string $id, string $event, User $user): void
    {
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('document_events')->insert(['tenant_id' => $this->tenantA->id, 'document_id' => $id, 'event' => $event, 'actor_user_id' => $user->id]));
    }

    /** @return list<array{string, string}> */
    private function events(string $id): array
    {
        return $this->withDatabaseTenant($this->tenantA, fn () => DB::table('document_events')->where('document_id', $id)->orderBy('created_at')->get()->map(fn ($row) => [$row->event, $row->actor_user_id])->all());
    }

    private function files(): array
    {
        return array_values(array_filter(Storage::disk(DocumentStore::DISK)->allFiles(), fn ($path) => ! str_starts_with($path, '.')));
    }
}
