<?php

namespace Tests\Feature\Assistance;

use App\Domain\Assistance\Services\AssistanceRequestService;
use App\Domain\Identity\Models\User;
use App\Domain\SocialAssessment\Services\AssistanceTypeService;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PgSql\Connection;
use PgSql\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Feature\RunsConcurrently;
use Throwable;

/** The sixth migration of Milestone 5, and rolling the milestone back, on a database that is in use. */
class AuthorApprovalMigrationTest extends AssistanceTestCase
{
    use RunsConcurrently;

    private const CREATES_REQUESTS = '2026_12_26_000003_create_assistance_request_tables';

    private const CREATES_DELIVERIES = '2026_12_26_000004_create_assistance_distribution_tables';

    private const STRENGTHENS_DELIVERY = '2026_12_26_000005_strengthen_assistance_delivery';

    private const KEEPS_AUTHORS = '2026_12_26_000006_keep_authors_from_approving';

    public static function migrationsThatDeleteRecords(): array
    {
        return [[self::CREATES_REQUESTS], [self::CREATES_DELIVERIES], [self::STRENGTHENS_DELIVERY], [self::KEEPS_AUTHORS]];
    }

    #[DataProvider('migrationsThatDeleteRecords')]
    public function test_it_is_not_rolled_back_once_there_are_requests(string $migration): void
    {
        $request = $this->draft();
        $this->assertRollbackRefused($migration);

        $editor = $this->approverWhoWrites('editor');
        $this->act(AssistanceRequestService::class, 'update', $editor, $request, ['notes' => 'Invented']);
        $this->submit($request);
        $this->assertRollbackRefused($migration);

        // Nothing is lost, so the editor still cannot decide.
        $this->assertSame([$editor->id], $this->withDatabaseTenant($this->tenantA, fn () => DB::table('assistance_request_editors')->pluck('user_id')->all()));
        $this->assertForbidden(fn () => $this->decideStep($editor, $request));
    }

    #[DataProvider('migrationsThatDeleteRecords')]
    public function test_nor_when_only_a_suspended_organization_has_any(string $migration): void
    {
        $administrator = $this->createAdministrator($this->tenantB, 'admin@b.test');
        $family = $this->family('F1', 'B1', $this->tenantB);
        $this->asTenant($this->tenantB, function () use ($administrator, $family) {
            $type = $this->app->make(AssistanceTypeService::class)->create($administrator, ['code' => 'food', 'name' => 'Food']);
            $this->app->make(AssistanceRequestService::class)->create($administrator, ['family_id' => $family->id, 'assistance_type_id' => $type->id]);
        });
        $this->owner()->table('tenants')->where('id', $this->tenantB->id)->update(['status' => 'suspended']);
        $this->createTenant('charity-c');

        $this->assertRollbackRefused($migration);
    }

    /** The levels of the rollback and of the application. */
    public static function rollbacksAtLevelsThatSeeTheLatestRows(): array
    {
        $cases = [[self::KEEPS_AUTHORS, 'read uncommitted', 'read committed']];
        foreach (self::migrationsThatDeleteRecords() as [$migration]) {
            foreach (['read committed', 'repeatable read', 'serializable'] as $level) {
                $cases[] = [$migration, 'read committed', $level];
            }
        }

        return $cases;
    }

    #[DataProvider('rollbacksAtLevelsThatSeeTheLatestRows')]
    public function test_nor_when_one_is_being_started(string $migration, string $level, string $applicationLevel): void
    {
        $session = $this->connectAt($applicationLevel);
        $this->assertNotFalse($this->startRequest($session));
        $rollback = $this->rollBackMeanwhile($migration, $session, fn () => $this->waitUntilBlocked(1, 'pgsql_owner'), $level);

        $this->assertStringContainsString('There are already assistance requests.', $rollback);
        $this->assertOneRequestIsKept();
    }

    public static function rollbacksAtLevelsThatDoNot(): array
    {
        return array_merge(...array_map(
            fn (array $migration) => [[$migration[0], 'repeatable read'], [$migration[0], 'serializable']], self::migrationsThatDeleteRecords(),
        ));
    }

    /** They would not show the request, even after waiting for it. */
    #[DataProvider('rollbacksAtLevelsThatDoNot')]
    public function test_it_is_refused_at_levels_that_hide_what_was_just_started(string $migration, string $level): void
    {
        $session = $this->connect();
        $this->assertNotFalse($this->startRequest($session));
        $rollback = $this->startRollback($migration, $level);

        try {
            for ($i = 0; $i < 500 && $rollback->isRunning() && ! $this->rollbackLocks(); $i++) {
                usleep(20_000);
            }
            pg_query($session, 'commit');
            $this->assertStringContainsString("This cannot be rolled back at the isolation level \"{$level}\".", $this->outcome($rollback));
            $this->assertOneRequestIsKept();
        } catch (Throwable $e) {
            $rollback->stop();
            Artisan::call('migrate:fresh', ['--database' => 'pgsql_owner', '--force' => true]);

            throw $e;
        } finally {
            pg_close($session);
        }
    }

    public static function whatTheApplicationSeesAfterwards(): array
    {
        return array_merge(...array_map(
            fn (string $level) => [[self::KEEPS_AUTHORS, $level, null], [self::CREATES_REQUESTS, $level, '42P01']], // undefined_table
            ['read committed', 'repeatable read', 'serializable'],
        ));
    }

    /** The other way round: the rollback has looked already. The request is then saved, or whoever starts it gets an error. */
    #[DataProvider('whatTheApplicationSeesAfterwards')]
    public function test_a_request_waits_for_a_rollback_that_came_first(string $migration, string $level, ?string $error): void
    {
        try {
            $this->rollBackLaterThan($migration);
            $session = $this->connectAt($level);
            DB::usingConnection('pgsql_owner', fn () => DB::transaction(function () use ($migration, $session) {
                (require database_path("migrations/{$migration}.php"))->down();
                $this->assertSame('0', DB::scalar('SHOW lock_timeout'));
                $this->sendRequest($session);
                $this->waitUntilBlocked(1, 'pgsql');
            }));

            $this->assertSame($error, pg_result_error_field(pg_get_result($session), PGSQL_DIAG_SQLSTATE) ?: null);
            pg_query($session, 'commit');
            if ($error === null) {
                $this->assertSame(1, $this->withDatabaseTenant($this->tenantA, fn () => DB::table('assistance_requests')->count()));
            }
        } finally {
            isset($session) && pg_close($session);
            Artisan::call('migrate:fresh', ['--database' => 'pgsql_owner', '--force' => true]);
        }
    }

    public static function rollbacksAndWhatTheApplicationReadFirst(): array
    {
        return array_merge(...array_map(
            fn (array $migration) => [[$migration[0], 'assistance_requests'], [$migration[0], 'users']], self::migrationsThatDeleteRecords(),
        ));
    }

    /** Dropping a table also locks those it refers to, which the application may have read already. */
    #[DataProvider('rollbacksAndWhatTheApplicationReadFirst')]
    public function test_a_rollback_and_a_request_never_wait_for_each_other(string $migration, string $readFirst): void
    {
        try {
            // As in a rollback of the whole milestone, whatever came later has gone already.
            $this->rollBackLaterThan($migration);
            $session = $this->connect();
            pg_query($session, "select count(*) from {$readFirst}");
            // Less than one attempt of the rollback may take, so it must not wait for the other tables while it holds the requests.
            pg_query($session, "set local statement_timeout = '500ms'");
            $rollback = $this->rollBackMeanwhile($migration, $session, function () use ($session) {
                $this->waitUntilRollbackLocks();
                $this->assertNotFalse(@pg_query($session, 'select count(*) from assistance_requests'), pg_last_error($session));
                $this->assertNotFalse(@$this->startRequest($session), pg_last_error($session));
            });

            $this->assertStringContainsString('There are already assistance requests.', $rollback);
            $this->assertSame(1, $this->withDatabaseTenant($this->tenantA, fn () => DB::table('assistance_requests')->count()));
        } finally {
            Artisan::call('migrate:fresh', ['--database' => 'pgsql_owner', '--force' => true]);
        }
    }

    /** Locking a table only later, while it already holds others, could make a rollback and the application wait for each other. */
    #[DataProvider('migrationsThatDeleteRecords')]
    public function test_it_locks_everything_it_needs_at_once(string $migration): void
    {
        try {
            $this->rollBackLaterThan($migration);
            $owner = $this->owner();
            // By number, because dropped tables have no name any more at the end.
            $tables = $owner->table('pg_class')->whereRaw("relkind = 'r' and relnamespace = 'public'::regnamespace")->pluck('relname', 'oid');
            $locked = fn () => $tables->only($owner->table('pg_locks')->whereRaw('pid = pg_backend_pid()')->whereNotNull('relation')
                ->whereNotIn('mode', ['AccessShareLock', 'RowShareLock', 'RowExclusiveLock'])->pluck('relation'))->values()->sort()->values()->all();
            $atOnce = null;
            $owner->listen(function (QueryExecuted $query) use (&$atOnce, $locked, $owner) {
                if ($atOnce === null && $query->connection === $owner && str_contains($query->sql, 'NOWAIT')) {
                    $atOnce = [];
                    $atOnce = $locked();
                }
            });

            $owner->beginTransaction();
            DB::usingConnection('pgsql_owner', fn () => (require database_path("migrations/{$migration}.php"))->down());
            $this->assertContains('assistance_requests', $atOnce);
            $this->assertSame($atOnce, $locked());
        } finally {
            $this->owner()->rollBack();
            Artisan::call('migrate:fresh', ['--database' => 'pgsql_owner', '--force' => true]);
        }
    }

    /** Although it could lock the requests, it never got the rest. */
    public function test_it_gives_up_while_the_application_stays_in_use(): void
    {
        $session = $this->connect();
        pg_query($session, 'select count(*) from users');

        try {
            $this->assertRollbackFails(self::KEEPS_AUTHORS, RuntimeException::class, 'The application is still in use.');
            $this->assertNotFalse($this->startRequest($session));
            pg_query($session, 'commit');
            $this->assertOneRequestIsKept();
        } finally {
            pg_close($session);
        }
    }

    /** Whoever opens a request while a rollback waits for the lock has to wait behind it. */
    #[DataProvider('migrationsThatDeleteRecords')]
    public function test_it_neither_waits_nor_keeps_others_waiting_without_a_limit(string $migration): void
    {
        [$busy, $other] = [$this->connect(), $this->connect()];
        pg_query($busy, 'select count(*) from assistance_requests');
        pg_query($other, "commit; set statement_timeout = '4s'"); // Fails instead of waiting for ever.
        $started = microtime(true);
        $rollback = $this->startRollback($migration);

        try {
            $this->waitUntilBlocked(1, 'pgsql_owner');
            for ($longest = 0; $rollback->isRunning(); usleep(20_000)) {
                $before = microtime(true);
                $this->assertNotFalse(@pg_query($other, 'select count(*) from assistance_requests'), pg_last_error($other));
                $longest = max($longest, microtime(true) - $before);
            }

            $this->assertStringContainsString('The application is still in use.', $this->outcome($rollback));
            $this->assertLessThan(3, $longest);
            $this->assertLessThan(15, microtime(true) - $started);
            $this->assertNotFalse($this->startRequest($busy));
            pg_query($busy, 'commit');
            $this->assertOneRequestIsKept();
        } finally {
            $rollback->stop();
            pg_close($busy);
            pg_close($other);
        }
    }

    public function test_it_does_not_try_again_after_other_errors(): void
    {
        $session = $this->connect();
        pg_query($session, 'select count(*) from assistance_requests');
        $this->owner()->statement("set statement_timeout = '300ms'");
        $started = microtime(true);

        try {
            $this->assertRollbackFails(self::KEEPS_AUTHORS, QueryException::class, 'SQLSTATE[57014]'); // query_canceled
            $this->assertLessThan(2, microtime(true) - $started);
        } finally {
            $this->owner()->statement('set statement_timeout = 0');
            pg_close($session);
        }
    }

    /** What docs/assistance.md says about a rollback that stopped halfway. */
    public function test_a_rollback_that_only_undid_the_sixth_is_repaired_by_migrating(): void
    {
        $this->rollBackLaterThan(self::STRENGTHENS_DELIVERY);

        try {
            $this->draft();
            $this->assertMigrationFails('migrate:rollback', 'There are already assistance requests.');
        } finally {
            Artisan::call('migrate', ['--database' => 'pgsql_owner', '--force' => true]);
        }

        $this->assertOneRequestIsKept();
    }

    /** With its own SQL. */
    public function test_an_interrupted_rollback_can_be_undone(): void
    {
        try {
            $this->rollBackLaterThan(self::CREATES_REQUESTS);
            $request = $this->draft(['items' => []])->id;
            $this->asOwner(fn ($owner) => $owner->table('assistance_request_items')->insert([
                'tenant_id' => $this->tenantA->id, 'revision_id' => $owner->table('assistance_request_revisions')->value('id'),
                'line_number' => 1, 'kind' => 'in_kind', 'description' => 'Food box', 'quantity' => 10, 'unit' => 'box',
            ]));

            $this->assertMigrationFails('migrate:rollback', 'Rolling this back would delete them.');
            $this->assertMigrationFails('migrate', 'This migration must run before Milestone 5 is used.');

            $listed = $this->documentedSql('If a rollback stopped halfway', 0, $this->tenantA);
            $this->assertSame([[$request, 'draft', 'Invented reason']], array_map(fn ($row) => [$row->id, $row->status, $row->reason], $listed));
            $this->assertSame(['Food box'], array_column(json_decode($listed[0]->items), 'description'));
            $this->assertSame([], $this->documentedSql('If a rollback stopped halfway', 0, $this->tenantB));

            // Never what somebody already submitted.
            $this->asOwner(fn ($owner) => $owner->table('assistance_requests')->update(['status' => 'in_review', 'request_number' => 1]));
            $this->documentedSql('If a rollback stopped halfway', 1, $this->tenantA);
            $this->assertSame([$request], array_column($this->documentedSql('If a rollback stopped halfway', 0, $this->tenantA), 'id'));
            $this->asOwner(fn ($owner) => $owner->table('assistance_requests')->update(['status' => 'draft', 'request_number' => null]));

            $this->documentedSql('If a rollback stopped halfway', 1, $this->tenantA);
            Artisan::call('migrate', ['--database' => 'pgsql_owner', '--force' => true]);
            $this->assertTrue($this->isInstalled());
        } catch (Throwable $e) {
            Artisan::call('migrate:fresh', ['--database' => 'pgsql_owner', '--force' => true]);

            throw $e;
        }
    }

    public function test_requests_from_before_it_are_kept_and_protected(): void
    {
        [$author, $submitter] = [$this->approverWhoWrites('author'), $this->approverWhoWrites('submitter')];

        // Without requests it can be rolled back, and run again. Whatever came later goes with it, and returns.
        $later = $this->owner()->table('migrations')->where('migration', '>=', self::KEEPS_AUTHORS)->count();
        $this->assertGreaterThan(0, $later);

        try {
            Artisan::call('migrate:rollback', ['--database' => 'pgsql_owner', '--step' => $later, '--force' => true]);
            $this->assertFalse($this->isInstalled());
            $request = $this->submit($this->draft(actor: $author), $submitter);
            $before = $this->rows();
        } finally {
            Artisan::call('migrate', ['--database' => 'pgsql_owner', '--force' => true]);
        }

        $this->assertTrue($this->isInstalled());
        // Later migrations may add columns, but keep these values.
        foreach ($this->rows() as $table => $rows) {
            $this->assertSame($before[$table], array_map(fn ($row, $old) => array_intersect_key($row, $old ?? []), $rows, $before[$table]), $table);
        }
        foreach ([$author, $submitter] as $user) {
            $this->assertForbidden(fn () => $this->decideStep($user, $request));
        }
        $this->decideStep($this->checker, $request);
    }

    private function assertRollbackRefused(string $migration): void
    {
        try {
            Artisan::call('migrate:rollback', [...$this->only($migration), '--force' => true]);
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('There are already assistance requests.', $e->getMessage());
            $this->assertTrue($this->isInstalled());

            return;
        }

        // For the tests that follow.
        Artisan::call('migrate:fresh', ['--database' => 'pgsql_owner', '--force' => true]);
        $this->fail('The migration was rolled back.');
    }

    /** Within this process, so that the end of its session does not hide a lock or setting that was left. */
    private function assertRollbackFails(string $migration, string $exception, string $message): void
    {
        try {
            Artisan::call('migrate:rollback', [...$this->only($migration), '--force' => true]);
            $this->fail('The migration was rolled back.');
        } catch (RuntimeException|QueryException $e) {
            $this->assertInstanceOf($exception, $e);
            $this->assertStringContainsString($message, $e->getMessage());
        }

        $this->assertSame(0, $this->owner()->transactionLevel());
        $this->assertSame(0, $this->owner()->scalar("select count(*) from pg_locks where pid = pg_backend_pid() and mode = 'AccessExclusiveLock'"));
        $this->assertSame('0', $this->owner()->scalar('show lock_timeout'));
        $this->assertTrue($this->isInstalled());
    }

    private function assertMigrationFails(string $command, string $message): void
    {
        try {
            Artisan::call($command, ['--database' => 'pgsql_owner', '--force' => true]);
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }

        $this->fail("{$command} did not fail.");
    }

    private function rollBackLaterThan(string $migration): void
    {
        $steps = $this->owner()->table('migrations')->where('migration', '>', $migration)->count();
        if ($steps > 0) { // 0 would mean the whole last batch.
            Artisan::call('migrate:rollback', ['--database' => 'pgsql_owner', '--step' => $steps, '--force' => true]);
        }
    }

    private function assertOneRequestIsKept(): void
    {
        $this->assertTrue($this->isInstalled());
        $this->assertSame(1, $this->withDatabaseTenant($this->tenantA, fn () => DB::table('assistance_requests')->count()));
    }

    private function connectAt(string $level): Connection
    {
        $session = $this->connect();
        pg_query($session, "rollback; begin isolation level {$level}");
        pg_query_params($session, "select set_config('app.current_tenant_id', $1, true)", [$this->tenantA->id]);

        return $session;
    }

    /** As the application does it; the ID, or false if PostgreSQL refuses. */
    private function startRequest(Connection $session): Result|false
    {
        return pg_query_params($session, ...$this->insertion());
    }

    /** Without waiting for the answer. */
    private function sendRequest(Connection $session): void
    {
        pg_send_query_params($session, ...$this->insertion());
    }

    /** @return array{string, list<string>} */
    private function insertion(): array
    {
        return ['insert into assistance_requests (tenant_id, family_id, assistance_type_id, assistance_type_name, created_by_user_id)
            values ($1, $2, $3, $4, $5) returning id', [$this->tenantA->id, $this->family->id, $this->food->id, 'Food', $this->officer->id]];
    }

    private function startRollback(string $migration, string $level = 'read committed'): Process
    {
        $options = array_map(fn ($name, $value) => "{$name}={$value}", array_keys($this->only($migration)), $this->only($migration));
        $rollback = new Process([PHP_BINARY, 'artisan', 'migrate:rollback', ...$options, '--force'], base_path(),
            ['APP_ENV' => 'testing', 'DB_DATABASE' => DB::getDatabaseName(), 'DB_URL' => '',
                'PGOPTIONS' => '-c default_transaction_isolation='.str_replace(' ', '\\ ', $level)], timeout: 30);
        $rollback->start();

        return $rollback;
    }

    /** Commits the session after the given steps, and returns what the rollback said. */
    private function rollBackMeanwhile(string $migration, Connection $session, Closure $steps, string $level = 'read committed'): string
    {
        $rollback = $this->startRollback($migration, $level);

        try {
            $steps();
            pg_query($session, 'commit');
        } catch (Throwable $e) {
            $rollback->stop();

            throw $e;
        } finally {
            pg_close($session);
        }

        return $this->outcome($rollback);
    }

    /** Until it waits for a lock, or is about to try again. */
    private function waitUntilRollbackLocks(): void
    {
        for ($i = 0; $i < 250; $i++) {
            if ($this->rollbackLocks()) {
                return;
            }

            usleep(20_000);
        }

        $this->fail('The rollback never locked the requests.');
    }

    private function rollbackLocks(): bool
    {
        return $this->owner()->table('pg_stat_activity')->whereRaw('datname = current_database() and usename = current_user and pid <> pg_backend_pid()')
            ->whereRaw("(wait_event_type = 'Lock' or query ~* '^rollback to savepoint')")->exists();
    }

    /** @return array<string, string> */
    private function only(string $migration): array
    {
        return ['--database' => 'pgsql_owner', '--path' => "database/migrations/{$migration}.php"];
    }

    private function isInstalled(): bool
    {
        $parts = [
            $this->owner()->table('migrations')->where('migration', self::KEEPS_AUTHORS)->exists(),
            $this->owner()->scalar("select to_regclass('assistance_request_editors') is not null"),
            $this->owner()->table('pg_policies')->where('policyname', 'approval_actions_not_by_author')->exists(),
        ];
        $this->assertCount(1, array_unique($parts), 'Partly installed.');

        return $parts[0];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        $tables = ['assistance_requests', 'assistance_request_revisions', 'assistance_request_items', 'approval_requests', 'approval_actions'];

        return $this->withDatabaseTenant($this->tenantA, fn () => array_combine($tables,
            array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $tables)));
    }

    private function approverWhoWrites(string $name): User
    {
        $user = $this->createUser($this->tenantA, "{$name}@a.test", ['assistance_requests.view', 'assistance_requests.create', 'assistance_requests.submit'], ['A1']);
        $this->shareRole($user, $this->checker);

        return $user;
    }
}
