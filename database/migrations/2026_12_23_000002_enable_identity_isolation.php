<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CURRENT_TENANT = "NULLIF(current_setting('app.current_tenant_id', true), '')::uuid";

    /** Users are deactivated, never deleted; assignments are added and removed, never edited. */
    private const RUNTIME_PRIVILEGES = [
        'users' => 'SELECT, INSERT, UPDATE',
        'roles' => 'SELECT, INSERT, UPDATE, DELETE',
        'role_permissions' => 'SELECT, INSERT, DELETE',
        'user_roles' => 'SELECT, INSERT, DELETE',
        'user_branch_access' => 'SELECT, INSERT, DELETE',
    ];

    public function up(): void
    {
        $runtimeRole = $this->runtimeRole();
        $currentTenant = self::CURRENT_TENANT;

        foreach (self::RUNTIME_PRIVILEGES as $table => $privileges) {
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;

                CREATE POLICY {$table}_tenant_isolation ON {$table}
                    USING (tenant_id = {$currentTenant})
                    WITH CHECK (tenant_id = {$currentTenant});

                GRANT {$privileges} ON {$table} TO {$runtimeRole};
                SQL);
        }

        // Restrictive policies are combined with the isolation policy using AND.
        // Only the owner role can create or change system roles and what they grant.
        $roleIsEditable = 'EXISTS (SELECT FROM roles r WHERE r.id = role_permissions.role_id AND NOT r.is_system)';

        DB::unprepared(<<<SQL
            CREATE POLICY roles_protect_system_insert ON roles AS RESTRICTIVE
                FOR INSERT TO {$runtimeRole} WITH CHECK (NOT is_system);
            CREATE POLICY roles_protect_system_update ON roles AS RESTRICTIVE
                FOR UPDATE TO {$runtimeRole} USING (NOT is_system) WITH CHECK (NOT is_system);
            CREATE POLICY roles_protect_system_delete ON roles AS RESTRICTIVE
                FOR DELETE TO {$runtimeRole} USING (NOT is_system);

            CREATE POLICY role_permissions_protect_system_insert ON role_permissions AS RESTRICTIVE
                FOR INSERT TO {$runtimeRole} WITH CHECK ({$roleIsEditable});
            CREATE POLICY role_permissions_protect_system_delete ON role_permissions AS RESTRICTIVE
                FOR DELETE TO {$runtimeRole} USING ({$roleIsEditable});

            GRANT SELECT ON permissions TO {$runtimeRole};
            SQL);
    }

    public function down(): void
    {
        $runtimeRole = $this->runtimeRole();

        DB::unprepared(<<<SQL
            REVOKE ALL ON permissions, users, roles, role_permissions, user_roles, user_branch_access FROM {$runtimeRole};
            DROP POLICY role_permissions_protect_system_delete ON role_permissions;
            DROP POLICY role_permissions_protect_system_insert ON role_permissions;
            DROP POLICY roles_protect_system_delete ON roles;
            DROP POLICY roles_protect_system_update ON roles;
            DROP POLICY roles_protect_system_insert ON roles;
            SQL);

        foreach (array_keys(self::RUNTIME_PRIVILEGES) as $table) {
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
