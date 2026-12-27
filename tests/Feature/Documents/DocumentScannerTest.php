<?php

namespace Tests\Feature\Documents;

use App\Domain\Documents\DocumentStore;
use App\Domain\Documents\Scanning\ClamAv;
use App\Domain\Documents\Scanning\ScannerUnavailable;
use App\Domain\Documents\Scanning\ScanResult;
use App\Domain\Documents\Services\DocumentService;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantStatus;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Finance\FinanceTestCase;
use Tests\Feature\RunsConcurrently;

/** The commands, as the scanner's role, with invented answers of the scanner. Uploading is the real one. */
class DocumentScannerTest extends FinanceTestCase
{
    use InventedFiles, RunsConcurrently;

    private FinancialTransaction $transaction;

    /** What the scanner says to a file that contains the word. */
    private ClamAv $scanner;

    protected function setUp(): void
    {
        parent::setUp();

        // Scans are dated by PostgreSQL.
        $this->travelBack();
        Storage::fake(DocumentStore::DISK);
        config(['documents.key' => 'test:'.base64_encode(str_repeat('k', 32)), 'documents.max_disk_usage' => 100]);
        $this->scanner = new class extends ClamAv
        {
            public bool $isAvailable = true;

            public int $checks = 0;

            /** Called for each file, to let time pass. */
            public ?\Closure $during = null;

            public array $seen = [];

            public array $answers = ['virus' => 'infected', 'strange' => 'unscannable', 'silent' => 'failed'];

            public function ensureTrustworthy(): array
            {
                $this->checks++;

                return $this->isAvailable ? ['scanner' => 'Invented 1', 'signatures_at' => now()->toImmutable()->subHour()] : throw new ScannerUnavailable('It is off.');
            }

            public function scan(string $bytes): ScanResult
            {
                $this->seen[] = $bytes;
                $this->during?->__invoke();
                // Nobody waits for the scanner with a transaction open.
                $open = DB::connection('pgsql_scanner')->transactionLevel();
                foreach ($this->answers as $word => $result) {
                    if (str_contains($bytes, $word) || $open > 0) {
                        return new ScanResult($open > 0 ? 'failed' : $result, $result === 'infected' && $open === 0 ? 'Invented.Finding' : null);
                    }
                }

                return new ScanResult('clean');
            }
        };
        $this->app->instance(ClamAv::class, $this->scanner);
        $this->transaction = $this->recorded('income', $this->account('BOX'), 25);
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            pg_close($connection);
        }
        DB::disconnect('pgsql_scanner');

        parent::tearDown();
    }

    public function test_waiting_files_are_scanned_and_infected_ones_deleted_at_once(): void
    {
        $this->artisan('documents:scan')->assertSuccessful();
        $this->assertSame(0, $this->scanner->checks);

        [$clean, $infected, $strange] = [$this->upload('fine'), $this->upload('virus'), $this->upload('strange')];
        $this->artisan('documents:scan')->expectsOutputToContain('Scanned: 3')->assertSuccessful();
        $this->assertSame(['clean', 'infected', 'unscannable'], array_map($this->state(...), [$clean, $infected, $strange]));
        // The record stays, with what was found. The file that could not be scanned stays for a week.
        $this->assertEqualsCanonicalizing([$clean, $strange], $this->files());
        $this->assertSame('Invented.Finding', $this->scans($infected)[0]->finding);
        $this->assertSame(['Invented 1', hash('sha256', $this->pdf('fine'))], [$this->scans($clean)[0]->scanner, $this->scans($clean)[0]->sha256]);
        foreach (['financial_document.infected', 'financial_document.contents_deleted', 'financial_document.unscannable'] as $event) {
            $this->assertContains($event, $this->loggedEvents());
        }
        $this->assertSame(['waiting' => 0, 'infected' => 1], array_intersect_key($this->send($this->admin, 'GET', '/financial-documents/scanning')->json(), ['waiting' => 1, 'infected' => 1]));

        // Nothing is scanned a second time.
        $this->artisan('documents:scan')->expectsOutputToContain('Scanned: 0');
        $this->age($strange, '6 days 23 hours');
        $this->artisan('documents:scan');
        $this->assertCount(2, $this->files());
        $this->age($strange, '2 hours');
        $this->artisan('documents:scan');
        $this->assertSame([$clean], $this->files());
        $this->assertSame('unscannable', $this->state($strange));
    }

    public function test_files_wait_while_the_scanner_cannot_be_trusted(): void
    {
        $id = $this->upload('virus');
        $this->scanner->isAvailable = false;
        $this->artisan('documents:scan')->expectsOutputToContain('It is off.')->assertFailed();
        $this->artisan('documents:scan')->assertFailed();
        $this->artisan('documents:scan', ['--check' => true])->assertFailed();
        $this->assertSame(['waiting', []], [$this->state($id), $this->scans($id)]);
        // Said once, not every minute.
        $this->assertCount(1, array_keys($this->loggedEvents(), 'document_scanner.unavailable'));

        $this->scanner->isAvailable = true;
        $this->artisan('documents:scan')->assertSuccessful();
        $this->artisan('documents:scan', ['--check' => true])->assertSuccessful();
        $this->assertSame('infected', $this->state($id));
    }

    public function test_the_check_covers_the_login_the_folder_and_the_keys(): void
    {
        $id = $this->upload('fine');
        $fails = function (array $settings) {
            $before = array_map(config(...), array_keys($settings));
            config($settings);
            DB::purge('pgsql_scanner');
            try {
                $this->assertNotSame(0, $this->withoutMockingConsoleOutput()->artisan('documents:scan', ['--check' => true]));
            } catch (QueryException $e) {
                $this->assertStringContainsString('authentication failed', $e->getMessage());
            } finally {
                config(array_combine(array_keys($settings), $before));
                DB::purge('pgsql_scanner');
            }
        };
        $fails(['documents.key' => '']);
        $fails(['documents.key' => 'test:'.base64_encode(str_repeat('x', 32))]);
        $fails(['database.connections.pgsql_scanner.password' => 'wrong']);
        $this->assertContains('document_scanner.crashed', $this->loggedEvents());

        // With a wrong key, files wait and lose no attempts.
        $key = config('documents.key');
        config(['documents.key' => 'test:'.base64_encode(str_repeat('x', 32))]);
        $this->assertSame(1, $this->artisan('documents:scan'));
        config(['documents.key' => 'new:'.base64_encode(str_repeat('n', 32))]);
        $this->assertSame(0, $this->artisan('documents:scan'));
        $this->assertContains('document_scanner.key_unavailable', $this->loggedEvents());
        $this->assertSame(['waiting', []], [$this->state($id), $this->scans($id)]);
        config(['documents.key' => $key]);
        $this->artisan('documents:scan');
        $this->assertSame('clean', $this->state($id));
    }

    public function test_one_bad_file_does_not_stop_the_others(): void
    {
        [$unreadable, $undeletable, $fine] = [$this->upload('fine'), $this->upload('virus'), $this->upload('fine')];
        // The tests may run as root, whom permissions do not stop. A store that behaves as if it was stopped.
        $this->app->instance(DocumentStore::class, new class($unreadable, $undeletable) extends DocumentStore
        {
            public function __construct(private readonly string $unreadable, private readonly string $undeletable) {}

            public function read(string $tenantId, string $documentId, string $keyName, string $sha256): string
            {
                if ($documentId === $this->unreadable) {
                    rename($path = Storage::disk(self::DISK)->path("{$tenantId}/{$documentId}"), "{$path}.x");
                }

                return parent::read($tenantId, $documentId, $keyName, $sha256);
            }

            public function delete(string $tenantId, string $documentId): bool
            {
                return $documentId === $this->undeletable ? throw new RuntimeException('It could not be deleted.') : parent::delete($tenantId, $documentId);
            }
        });
        $this->artisan('documents:scan')->expectsOutputToContain('Scanned: 3')->assertSuccessful();
        $this->artisan('documents:scan')->assertSuccessful();
        $this->assertSame(['failed', 'infected', 'clean'], array_map($this->state(...), [$unreadable, $undeletable, $fine]));
        $this->assertCount(1, array_keys($this->loggedEvents(), 'financial_document.contents_not_deleted'));
    }

    public function test_a_file_that_could_not_be_scanned_gets_another_chance(): void
    {
        [$id, $gone] = [$this->upload('strange'), $this->upload('strange')];
        $this->artisan('documents:scan');
        Storage::disk(DocumentStore::DISK)->delete("{$this->tenantA->id}/{$gone}");
        $this->artisan('documents:scan')->expectsOutputToContain('Scanned: 0');
        $this->artisan('documents:scan', ['--again' => true])->expectsOutputToContain('Scanned: 1');
        $this->assertCount(1, $this->scans($gone));

        $this->scanner->answers = [];
        $this->age($id, '1 day');
        $this->artisan('documents:scan', ['--recent' => true])->expectsOutputToContain('Scanned: 1');
        $this->assertSame('clean', $this->state($id));
    }

    public function test_the_scanner_is_checked_again_during_a_long_run(): void
    {
        array_map(fn () => $this->upload('fine'), range(1, 3));
        $this->scanner->during = fn () => $this->travel(6)->minutes();
        $this->artisan('documents:scan', ['--seconds' => 3600])->expectsOutputToContain('Scanned: 3');
        $this->assertSame(2, $this->scanner->checks);
    }

    public function test_organizations_take_turns_also_from_one_run_to_the_next(): void
    {
        $ids = array_map(fn () => $this->upload('fine'), range(1, 3));
        $other = $this->uploadForB();
        // Each run has time for one file.
        $this->scanner->during = fn () => $this->travel(1)->minutes();
        $this->artisan('documents:scan')->expectsOutputToContain('Scanned: 1');
        $this->artisan('documents:scan')->expectsOutputToContain('Scanned: 1');
        $this->assertSame('clean', $this->state($other, $this->tenantB));
        $this->assertSame(['clean', 'waiting', 'waiting'], array_map($this->state(...), $ids));

        // And within one run.
        $this->scanner->during = null;
        $this->scanner->seen = [];
        $second = $this->uploadForB('again');
        $this->artisan('documents:scan')->expectsOutputToContain('Scanned: 3');
        $this->assertStringContainsString('again', implode('', array_slice($this->scanner->seen, 0, 2)));
        $this->assertSame('clean', $this->state($second, $this->tenantB));
    }

    /** As with very many of them: each run has time to look at one organization only. */
    public function test_looking_for_work_also_takes_turns(): void
    {
        $tenants = [$this->tenantA->id, $this->tenantB->id];
        sort($tenants);
        // The other one comes first, and has nothing to do.
        $isA = $tenants[1] === $this->tenantA->id;
        $id = $isA ? $this->upload('fine') : $this->uploadForB();
        DB::connection('pgsql_scanner')->listen(fn ($query) => $query->connectionName === 'pgsql_scanner' && str_contains($query->sql, 'cross join lateral') ? $this->travel(1)->minutes() : null);
        $this->artisan('documents:scan')->expectsOutputToContain('Scanned: 0');
        $this->assertContains('document_scanner.out_of_time', $this->loggedEvents());
        $this->artisan('documents:scan')->expectsOutputToContain('Scanned: 1');
        $this->assertSame('clean', $this->state($id, $isA ? $this->tenantA : $this->tenantB));
    }

    /** Otherwise nights without enough time would scan the same files again and again. */
    public function test_the_nightly_run_begins_with_what_waits_longest_and_says_if_something_is_left(): void
    {
        $ids = array_map(fn () => $this->upload('fine'), range(1, 3));
        $this->artisan('documents:scan')->expectsOutputToContain('Scanned: 3');
        $this->assertNotContains('document_scanner.out_of_time', $this->loggedEvents());
        $counts = fn () => array_map(fn ($id) => count($this->scans($id)), $ids);
        // It reaches every organization, and then has time for two files. The other organization has none.
        $this->scanner->during = fn () => $this->travel(1)->minutes();
        foreach ([[1, 3], [2, 4], [3, 5], [4, 6]] as [$night, $sum]) {
            array_map(fn ($id) => $this->age($id, '1 day'), $ids);
            Cache::forget('documents.served_last.recent');
            $this->artisan('documents:scan', ['--recent' => true, '--seconds' => 90]);
            $this->assertLessThanOrEqual(1, max($counts()) - min($counts()), "Night {$night}");
        }
        $this->assertSame(3 + 2 * 4, array_sum($counts()));
        $this->assertContains('document_scanner.out_of_time', $this->loggedEvents());
    }

    public function test_failed_attempts_are_repeated_with_pauses_and_then_given_up(): void
    {
        $id = $this->upload('silent');
        $run = function (array $options = []) use ($id) {
            $this->artisan('documents:scan', $options)->assertSuccessful();

            return count($this->scans($id));
        };
        $this->assertSame([1, 1], [$run(), $run()]);
        foreach ([[4, 1], [2, 2], [58, 2], [3, 3], [357, 3], [4, 4], [957, 4], [4, 5]] as [$minutes, $expected]) {
            $this->age($id, "{$minutes} minutes");
            $this->assertSame($expected, $run(), "After {$minutes} more minutes");
        }
        $this->send($this->admin, 'GET', '/financial-documents/scanning')->assertJson(['waiting' => 0, 'gave_up' => 1]);
        $this->age($id, '30 days');
        $this->assertSame(5, $run());
        $this->assertSame(['failed', [$id]], [$this->state($id), $this->files()]);

        $this->scanner->answers = [];
        $this->assertSame(6, $run(['--again' => true]));
        $this->assertSame('clean', $this->state($id));
    }

    public function test_a_damaged_file_is_not_shown_to_the_scanner(): void
    {
        $id = $this->upload('fine');
        Storage::disk(DocumentStore::DISK)->append("{$this->tenantA->id}/{$id}", 'x');
        $this->artisan('documents:scan')->assertSuccessful();
        $this->assertSame(['failed', []], [$this->state($id), $this->scanner->seen]);
    }

    public function test_recent_files_are_scanned_again_and_a_late_finding_keeps_the_file(): void
    {
        [$found, $old, $fine] = [$this->upload('sleeper'), $this->upload('sleeper'), $this->upload('fine')];
        $this->artisan('documents:scan');
        $this->artisan('documents:scan', ['--recent' => true])->expectsOutputToContain('Scanned: 0');

        foreach ([$found, $old, $fine] as $id) {
            $this->age($id, '1 day');
        }
        $this->age($old, '30 days');
        $this->scanner->answers = ['sleeper' => 'infected'];
        $this->artisan('documents:scan', ['--recent' => true])->expectsOutputToContain('Scanned: 2')->assertSuccessful();
        $this->artisan('documents:scan');
        // Blocked, but not deleted: it may be evidence, and the finding wrong.
        $this->assertSame(['infected', 'clean', 'clean'], array_map($this->state(...), [$found, $old, $fine]));
        $this->assertCount(3, $this->files());
    }

    public function test_a_deletion_that_was_interrupted_is_made_up_for(): void
    {
        $id = $this->upload('virus');
        $this->withinScanner($this->tenantA, fn ($db) => $db->table('document_scans')->insert(['tenant_id' => $this->tenantA->id, 'document_id' => $id, 'result' => 'infected',
            'sha256' => hash('sha256', $this->pdf('virus')), 'finding' => 'x', 'scanner' => 'x']));
        $this->assertSame([$id], $this->files());
        $this->scanner->isAvailable = false;
        $this->artisan('documents:scan');
        $this->assertSame([], $this->files());
    }

    public function test_every_organization_is_served_also_an_inactive_one(): void
    {
        $ids = array_map(fn () => $this->upload('fine'), range(1, 7));
        $other = $this->uploadForB();
        $this->owner()->table('tenants')->where('id', $this->tenantB->id)->update(['status' => TenantStatus::Suspended->value]);
        $this->artisan('documents:scan')->expectsOutputToContain('Scanned: 8');
        $this->assertSame(['clean'], array_values(array_unique(array_map($this->state(...), $ids))));
        $this->assertSame('clean', $this->state($other, $this->tenantB));

        // It stops in time, and not in the middle of a file.
        $next = $this->upload('fine');
        $this->artisan('documents:scan', ['--seconds' => 0])->expectsOutputToContain('Scanned: 0');
        $this->assertSame('waiting', $this->state($next));
    }

    public function test_two_processes_do_not_scan_the_same(): void
    {
        $id = $this->upload('fine');
        $other = $this->connect();
        pg_query($other, "select pg_advisory_lock(hashtextextended('documents:waiting', 0))");
        $this->artisan('documents:scan')->expectsOutputToContain('Another process')->assertSuccessful();
        $this->assertSame('waiting', $this->state($id));
        // The nightly run has a lock of its own.
        $this->artisan('documents:scan', ['--recent' => true])->expectsOutputToContain('Scanned: 0');
        pg_query($other, "select pg_advisory_unlock(hashtextextended('documents:waiting', 0))");
        $this->artisan('documents:scan')->expectsOutputToContain('Scanned: 1');
        // And it let go of it.
        $this->assertSame('t', pg_fetch_result(pg_query($other, "select pg_try_advisory_lock(hashtextextended('documents:waiting', 0))"), 0, 0));
    }

    public function test_leftover_files_are_removed_but_never_those_with_a_record(): void
    {
        $kept = [$this->upload('fine'), $this->uploadForB()];
        $store = app(DocumentStore::class);
        [$old, $young] = [(string) Str::uuid(), (string) Str::uuid()];
        $store->write($this->tenantA->id, $old, 'x');
        $store->write($this->tenantA->id, $young, 'x');
        $disk = Storage::disk(DocumentStore::DISK);
        foreach ([...$disk->allFiles()] as $path) {
            touch($disk->path($path), time() - (str_contains($path, $young) ? 86000 : 90000));
        }

        // Unknown whether they belong together, as after going back to a backup.
        $this->artisan('documents:clean-up')->expectsOutputToContain('not confirmed')->assertFailed();
        $store->rememberDatabase('another');
        $this->artisan('documents:clean-up')->expectsOutputToContain('not confirmed')->assertFailed();
        $this->artisan('documents:clean-up', ['--accept-database' => true])->assertSuccessful();
        $this->assertCount(4, $this->files());

        // Each part of the identity counts.
        $identity = $store->rememberedDatabase();
        $parts = explode('/', $identity);
        $real = $this->owner()->selectOne('select (select system_identifier from pg_control_system()) as system, (select timeline_id from pg_control_checkpoint()) as timeline,
            (select oid from pg_database where datname = current_database()) as number');
        $this->assertSame(array_map(strval(...), array_values((array) $real)), $parts);
        foreach (array_keys($parts) as $i) {
            $store->rememberDatabase(implode('/', array_replace($parts, [$i => '9'])));
            $this->artisan('documents:clean-up')->expectsOutputToContain('not confirmed')->assertFailed();
        }
        $store->rememberDatabase($identity);

        $this->artisan('documents:clean-up')->expectsOutputToContain('Set aside: 1. Deleted after a month: 0.')->assertSuccessful();
        $this->assertEqualsCanonicalizing([...$kept, $young], $this->files());
        $this->assertContains('document_file.set_aside', $this->loggedEvents());
        $aside = $disk->path(".set-aside/{$this->tenantA->id}/{$old}");
        $this->assertFileExists($aside);
        touch($aside, time() - 29 * 86400);
        $this->artisan('documents:clean-up')->expectsOutputToContain('Set aside: 0. Deleted after a month: 0.');
        touch($aside, time() - 31 * 86400);
        $this->artisan('documents:clean-up')->expectsOutputToContain('Set aside: 0. Deleted after a month: 1.');
        $this->assertFileDoesNotExist($aside);

        for ($i = 0; $i < 101; $i++) {
            $store->write($this->tenantA->id, $id = (string) Str::uuid(), 'x');
            touch($disk->path("{$this->tenantA->id}/{$id}"), time() - 90000);
        }
        $this->artisan('documents:clean-up')->expectsOutputToContain('--leftovers=101')->assertFailed();
        $this->artisan('documents:clean-up', ['--leftovers' => '100'])->expectsOutputToContain('101 files')->assertFailed();
        $this->assertCount(104, $this->files());
        // Someone counted and compared them.
        $this->artisan('documents:clean-up', ['--leftovers' => '101'])->expectsOutputToContain('Set aside: 101')->assertSuccessful();
        $this->assertCount(3, $this->files());
    }

    public function test_leftovers_wait_a_month_however_old_they_are_and_not_for_each_other(): void
    {
        $this->artisan('documents:clean-up', ['--accept-database' => true]);
        $store = app(DocumentStore::class);
        $ids = array_map(fn () => (string) Str::uuid(), range(1, 3));
        sort($ids);
        $disk = Storage::disk(DocumentStore::DISK);
        foreach ($ids as $id) {
            $store->write($this->tenantA->id, $id, 'x');
            touch($disk->path("{$this->tenantA->id}/{$id}"), time() - 60 * 86400);
        }
        $this->app->instance(DocumentStore::class, new class($ids[0]) extends DocumentStore
        {
            public function __construct(private readonly string $stuck) {}

            public function setAside(string $tenantId, string $documentId): void
            {
                $documentId === $this->stuck ? throw new RuntimeException('It cannot be moved.') : parent::setAside($tenantId, $documentId);
            }
        });
        $this->artisan('documents:clean-up')->expectsOutputToContain('Set aside: 2. Deleted after a month: 0.')->expectsOutputToContain('cannot move: 1')->assertFailed();
        $this->assertSame([$ids[0]], $this->files());
        $this->assertCount(2, $disk->allFiles(".set-aside/{$this->tenantA->id}"));
        $this->assertCount(1, array_keys($this->loggedEvents(), 'document_file.not_set_aside'));
    }

    public function test_after_going_back_to_a_snapshot_newer_files_stay(): void
    {
        $this->artisan('documents:clean-up', ['--accept-database' => true]);
        [$scanned, $seen] = [$this->upload('fine'), $this->upload('fine')];
        // One was seen by the scanner, the other only by the nightly run.
        $this->withinScanner($this->tenantA, fn ($db) => $db->table('document_scans')->insert(['tenant_id' => $this->tenantA->id, 'document_id' => $seen, 'result' => 'unscannable']));
        $this->artisan('documents:scan')->expectsOutputToContain('Scanned: 1');
        $disk = Storage::disk(DocumentStore::DISK);
        $path = fn (string $id) => $disk->path("{$this->tenantA->id}/{$id}");
        $this->assertSame([0400, 0600], [fileperms($path($scanned)) & 0777, fileperms($path($seen)) & 0777]);
        array_map(fn ($id) => touch($path($id), time() - 90000), [$scanned, $seen]);
        $this->artisan('documents:clean-up')->assertSuccessful();
        $this->assertSame(0400, fileperms($path($seen)) & 0777);

        // The same database, but older: it has the same identity and does not know the files.
        $this->owner()->statement('TRUNCATE documents CASCADE');
        $this->artisan('documents:clean-up')->expectsOutputToContain('2 files had a record before')->assertFailed();
        $this->assertCount(2, $this->files());

        // Only after someone confirmed it, also for those that become old enough later.
        touch($path($seen));
        $this->artisan('documents:clean-up', ['--accept-database' => true]);
        $this->artisan('documents:clean-up')->expectsOutputToContain('Set aside: 1')->assertSuccessful();
        touch($path($seen), time() - 90000);
        $this->artisan('documents:clean-up')->expectsOutputToContain('Set aside: 1')->assertSuccessful();
    }

    private function upload(string $contents): string
    {
        return $this->act(DocumentService::class, 'upload', $this->admin, $this->transaction, [
            'file' => UploadedFile::fake()->createWithContent('x.pdf', $this->pdf($contents)), 'client_reference' => (string) Str::uuid(),
        ])->id;
    }

    /** Written directly: the other organization has no accounts here. */
    private function uploadForB(string $contents = 'fine'): string
    {
        $user = $this->createUser($this->tenantB, Str::random(8).'@b.test')->id;
        $code = Str::upper(Str::random(8));

        return $this->withDatabaseTenant($this->tenantB, function () use ($user, $code, $contents) {
            $own = ['tenant_id' => $this->tenantB->id];
            [$account, $category, $transaction, $id] = array_map(fn () => (string) Str::uuid(), range(1, 4));
            DB::table('financial_accounts')->insert([...$own, 'id' => $account, 'code' => $code, 'name' => 'n', 'type' => 'cashbox', 'branch_id' => $this->branches['B1'], 'currency' => 'EGP']);
            DB::table('financial_categories')->insert([...$own, 'id' => $category, 'code' => $code, 'name' => 'n', 'direction' => 'income']);
            DB::table('financial_transactions')->insert([...$own, 'id' => $transaction, 'type' => 'income', 'transaction_date' => '2026-06-10', 'amount' => 5, 'currency' => 'EGP',
                'destination_account_id' => $account, 'category_id' => $category, 'client_reference' => (string) Str::uuid(), 'recorded_by_user_id' => $user]);
            DB::table('documents')->insert([...$own, ...app(DocumentStore::class)->write($this->tenantB->id, $id, $this->pdf($contents)), 'id' => $id, 'original_name' => 'b.pdf',
                'mime_type' => 'application/pdf', 'client_reference' => (string) Str::uuid(), 'uploaded_by_user_id' => $user]);
            DB::table('financial_transaction_documents')->insert([...$own, 'document_id' => $id, 'financial_transaction_id' => $transaction]);

            return $id;
        });
    }

    /** Makes a document and its scans older. Only the owner can. */
    private function age(string $id, string $interval): void
    {
        $this->owner()->transaction(function ($database) use ($id, $interval) {
            $database->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $database->update('update documents set created_at = created_at - ?::interval where id = ?', [$interval, $id]);
            $database->update('update document_scans set scanned_at = scanned_at - ?::interval, signatures_at = signatures_at - ?::interval where document_id = ?', [$interval, $interval, $id]);
        });
    }

    private function state(string $id, ?Tenant $tenant = null): string
    {
        return $this->withinScanner($tenant ?? $this->tenantA, fn ($db) => $db->table('document_states')->where('document_id', $id)->value('state'));
    }

    private function scans(string $id): array
    {
        return $this->withinScanner($this->tenantA, fn ($db) => $db->table('document_scans')->where('document_id', $id)->get()->all());
    }

    private function withinScanner(Tenant $tenant, callable $callback): mixed
    {
        return DB::connection('pgsql_scanner')->transaction(function ($db) use ($tenant, $callback) {
            $db->select("select set_config('app.current_tenant_id', ?, true)", [$tenant->id]);

            return $callback($db);
        });
    }

    /** @return list<string> IDs. */
    private function files(): array
    {
        return array_values(array_map(basename(...), array_filter(Storage::disk(DocumentStore::DISK)->allFiles(), fn ($path) => ! str_starts_with($path, '.'))));
    }
}
