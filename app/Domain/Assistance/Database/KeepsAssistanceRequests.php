<?php

namespace App\Domain\Assistance\Database;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** For migrations whose rollback would delete something about assistance requests. */
trait KeepsAssistanceRequests
{
    /** How long one attempt may wait, because everyone who opens a request then waits behind it. */
    private const LOCK_WAIT_MS = 1000;

    /** No attempt starts later than this. */
    private const GIVE_UP_AFTER_MS = 5000;

    /**
     * Refuses if any organization has requests, and lets nobody start one until this rollback ends.
     *
     * @param  list<string>  $tables  What the rollback drops or changes
     */
    private function ensureNoRequests(array $tables, string $loss): void
    {
        $this->ensureLatestRowsAreSeen();
        $this->lockForRollback($tables);

        // Row-level security also binds the owner, so tenants are looked at one at a time.
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::select("select set_config('app.current_tenant_id', ?, true)", [$tenantId]);

            if (DB::table('assistance_requests')->exists()) {
                throw new RuntimeException("There are already assistance requests. Rolling this back would delete {$loss}.");
            }
        }

        DB::select("select set_config('app.current_tenant_id', '', true)");
    }

    /** These levels keep showing the rows from before the locks, so a request started meanwhile would be deleted unseen. */
    private function ensureLatestRowsAreSeen(): void
    {
        $level = DB::scalar('SHOW transaction_isolation');

        if (in_array($level, ['repeatable read', 'serializable'], true)) {
            throw new RuntimeException("This cannot be rolled back at the isolation level \"{$level}\". Use \"read committed\", the default of PostgreSQL.");
        }
    }

    /**
     * Dropping a table also locks those it refers to. The application may hold some of them while it waits for others,
     * so this only waits while it holds nothing itself, and starts again if it cannot get the rest at once. Between two
     * attempts, those who waited behind it can go on.
     */
    private function lockForRollback(array $tables): void
    {
        $referenced = DB::table('pg_constraint')->where('contype', 'f')
            ->whereIn('conrelid', array_map(fn (string $table) => DB::raw("'{$table}'::regclass"), $tables))
            ->distinct()->selectRaw('confrelid::regclass::text AS name')->pluck('name')->all();
        $rest = implode(', ', array_diff(array_unique([...$tables, ...$referenced]), ['assistance_requests']));

        $lockTimeout = DB::scalar("select current_setting('lock_timeout')");
        $giveUpAt = hrtime(true) + self::GIVE_UP_AFTER_MS * 1_000_000;

        while (true) {
            try {
                // Within the migration's transaction this is a savepoint, so a failure releases all of these locks.
                DB::transaction(function () use ($rest, $lockTimeout) {
                    DB::select("select set_config('lock_timeout', ?, true)", [self::LOCK_WAIT_MS.'ms']);
                    DB::statement('LOCK TABLE assistance_requests IN ACCESS EXCLUSIVE MODE');
                    DB::statement("LOCK TABLE {$rest} IN ACCESS EXCLUSIVE MODE NOWAIT");
                    DB::select("select set_config('lock_timeout', ?, true)", [$lockTimeout]);
                });

                return;
            } catch (QueryException $e) {
                if ($e->getCode() !== '55P03') { // lock_not_available
                    throw $e;
                }
                if (hrtime(true) >= $giveUpAt) {
                    throw new RuntimeException('The application is still in use. Close it, then roll back again.', previous: $e);
                }
                usleep(100_000);
            }
        }
    }
}
