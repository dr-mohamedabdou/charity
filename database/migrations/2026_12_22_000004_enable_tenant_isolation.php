<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CURRENT_TENANT = "NULLIF(current_setting('app.current_tenant_id', true), '')::uuid";

    public function up(): void
    {
        $runtimeRole = $this->runtimeRole();
        $currentTenant = self::CURRENT_TENANT;

        foreach (['branches', 'tenant_settings'] as $table) {
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;

                CREATE POLICY {$table}_tenant_isolation ON {$table}
                    USING (tenant_id = {$currentTenant})
                    WITH CHECK (tenant_id = {$currentTenant});

                GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO {$runtimeRole};
                SQL);
        }

        // Not forced: the resolver function below runs as the table owner and has
        // to see tenants before any context exists. The runtime role stays bound
        // by the policy and may only read. OR REPLACE, because migrate:fresh drops
        // tables but leaves functions behind.
        DB::unprepared(<<<SQL
            ALTER TABLE tenants ENABLE ROW LEVEL SECURITY;

            CREATE POLICY tenants_read_current ON tenants
                FOR SELECT USING (id = {$currentTenant});

            GRANT SELECT ON tenants TO {$runtimeRole};

            CREATE OR REPLACE FUNCTION public.resolve_tenant_by_slug(requested_slug text)
                RETURNS TABLE (id uuid, status text)
                LANGUAGE sql STABLE SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
                AS 'SELECT t.id, t.status::text FROM public.tenants t WHERE t.slug = requested_slug';

            REVOKE ALL ON FUNCTION public.resolve_tenant_by_slug(text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION public.resolve_tenant_by_slug(text) TO {$runtimeRole};
            SQL);
    }

    public function down(): void
    {
        $runtimeRole = $this->runtimeRole();

        // Isolation is removed only after the runtime role has lost all access.
        DB::unprepared(<<<SQL
            REVOKE ALL ON tenants, branches, tenant_settings FROM {$runtimeRole};
            DROP FUNCTION public.resolve_tenant_by_slug(text);

            DROP POLICY tenants_read_current ON tenants;
            ALTER TABLE tenants DISABLE ROW LEVEL SECURITY;
            SQL);

        foreach (['branches', 'tenant_settings'] as $table) {
            DB::unprepared(<<<SQL
                DROP POLICY {$table}_tenant_isolation ON {$table};
                ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY;
                ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY;
                SQL);
        }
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
};
