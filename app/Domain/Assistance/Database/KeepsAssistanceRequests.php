<?php

namespace App\Domain\Assistance\Database;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** For migrations whose rollback would delete something about assistance requests. */
trait KeepsAssistanceRequests
{
    /**
     * Refuses if any organization has requests, and lets nobody start one until this rollback ends.
     *
     * @param  list<string>  $tables  What the rollback drops or changes
     */
    private function ensureNoRequests(array $tables, string $loss): void
    {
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

    /**
     * Dropping a table also locks those it refers to. The application may hold some of them while it waits for others,
     * so this only waits while it holds nothing itself, and starts again if it cannot get the rest at once.
     */
    private function lockForRollback(array $tables): void
    {
        $referenced = DB::table('pg_constraint')->where('contype', 'f')
            ->whereIn('conrelid', array_map(fn (string $table) => DB::raw("'{$table}'::regclass"), $tables))
            ->distinct()->selectRaw('confrelid::regclass::text AS name')->pluck('name')->all();
        $rest = implode(', ', array_diff(array_unique([...$tables, ...$referenced]), ['assistance_requests']));

        for ($attempt = 1; ; $attempt++) {
            try {
                // Within the migration's transaction this is a savepoint, so a failure releases all of these locks.
                DB::transaction(function () use ($rest) {
                    DB::statement('LOCK TABLE assistance_requests IN ACCESS EXCLUSIVE MODE');
                    DB::statement("LOCK TABLE {$rest} IN ACCESS EXCLUSIVE MODE NOWAIT");
                });

                return;
            } catch (QueryException $e) {
                if ($e->getCode() !== '55P03') { // lock_not_available
                    throw $e;
                }
                if ($attempt === 50) {
                    throw new RuntimeException('The application is still in use. Close it, then roll back again.', previous: $e);
                }
                usleep(100_000);
            }
        }
    }
}
