<?php

namespace App\Domain\Tenancy\Database;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * For migrations that create tenant-owned tables. Released migrations depend on
 * this, so its effect must not change.
 */
trait SecuresTenantTables
{
    /** Isolates a table by tenant and gives the runtime role only the listed privileges. */
    private function secureTenantTable(string $table, string $privileges): void
    {
        $runtimeRole = $this->runtimeRole();
        $currentTenant = "NULLIF(current_setting('app.current_tenant_id', true), '')::uuid";

        DB::unprepared(<<<SQL
            ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;

            CREATE POLICY {$table}_tenant_isolation ON {$table}
                USING (tenant_id = {$currentTenant})
                WITH CHECK (tenant_id = {$currentTenant});

            GRANT {$privileges} ON {$table} TO {$runtimeRole};
            SQL);
    }

    /** The quoted role the application connects as, which must not be the one migrating. */
    private function runtimeRole(): string
    {
        $role = (string) config('database.connections.pgsql.username');

        if ($role === '' || $role === DB::scalar('select current_user')) {
            throw new RuntimeException(
                'Run migrations as the owner role (--database=pgsql_owner), with DB_USERNAME set to a different runtime role.'
            );
        }

        return '"'.str_replace('"', '""', $role).'"';
    }
}
