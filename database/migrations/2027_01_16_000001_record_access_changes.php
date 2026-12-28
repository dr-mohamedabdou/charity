<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Records every change of who may do what, by the database itself: also changes by direct SQL and by the owner's role.
 * Holds IDs, settings and the names of changed fields, never names, addresses or passwords. See docs/iam-architecture.md.
 */
return new class extends Migration
{
    /** What is recorded with its value, by table. Of other fields, only that they changed. */
    private const SHOWN = [
        'users' => ['INSERT OR UPDATE OF branch_id, name, email, is_active, organization_wide_access', 'id,branch_id,is_active,organization_wide_access'],
        'user_passwords' => ['INSERT OR UPDATE', 'user_id'],
        'user_roles' => ['INSERT OR DELETE', 'user_id,role_id'],
        'user_branch_access' => ['INSERT OR DELETE', 'user_id,branch_id'],
        'roles' => ['INSERT OR UPDATE OR DELETE', 'id,code,is_system,is_active'],
        'role_permissions' => ['INSERT OR DELETE', 'role_id,permission_id'],
        'approval_workflows' => ['INSERT OR UPDATE', 'id,assistance_type_id,is_active'],
        'approval_workflow_versions' => ['INSERT OR UPDATE', 'id,approval_workflow_id,version,published_at'],
        'approval_workflow_steps' => ['INSERT OR DELETE', 'id,workflow_version_id,step_order,role_id'],
        'assistance_types' => ['INSERT OR UPDATE', 'id,code,applies_to,is_active,requires_eligibility,requires_assessment'],
        'families' => ['UPDATE OF branch_id', 'id,branch_id'],
        'beneficiaries' => ['UPDATE OF branch_id', 'id,branch_id'],
        'financial_account_assignments' => ['INSERT OR UPDATE', 'id,financial_account_id,user_id,is_custodian,ended_at'],
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '10s';

            -- It may be there with its records, because going back keeps them.
            CREATE TABLE IF NOT EXISTS access_changes (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                -- Who was signed in. Null for work with another role of the database, such as creating the first administrator.
                actor_user_id uuid,
                database_role name NOT NULL,
                changed_table name NOT NULL,
                change varchar(6) NOT NULL CHECK (change IN ('INSERT', 'UPDATE', 'DELETE')),
                changed_fields text[],
                before jsonb,
                after jsonb,
                FOREIGN KEY (tenant_id, actor_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT
            );
            CREATE INDEX IF NOT EXISTS access_changes_tenant_index ON access_changes (tenant_id, id);

            -- No privileges for any other role, not even reading: only the function below adds to it.
            ALTER TABLE access_changes ENABLE ROW LEVEL SECURITY;
            ALTER TABLE access_changes FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS access_changes_tenant_isolation ON access_changes;
            CREATE POLICY access_changes_tenant_isolation ON access_changes
                USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

            -- With the rights of the owner, because the role that makes the change must not be able to write here itself.
            CREATE OR REPLACE FUNCTION record_access_change() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE
                shown text[] := string_to_array(TG_ARGV[0], ',');
                earlier jsonb := CASE WHEN TG_OP <> 'INSERT' THEN to_jsonb(OLD) END;
                later jsonb := CASE WHEN TG_OP <> 'DELETE' THEN to_jsonb(NEW) END;
                fields text[];
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    SELECT array_agg(key ORDER BY key) INTO fields FROM jsonb_each(later)
                        WHERE value IS DISTINCT FROM earlier -> key AND key NOT IN ('updated_at', 'last_login_at');

                    IF fields IS NULL THEN
                        RETURN NULL;
                    END IF;
                END IF;

                INSERT INTO access_changes (tenant_id, actor_user_id, database_role, changed_table, change, changed_fields, before, after)
                VALUES ((COALESCE(later, earlier) ->> 'tenant_id')::uuid, current_actor(), session_user, TG_TABLE_NAME, TG_OP, fields,
                    (SELECT jsonb_object_agg(key, value) FROM jsonb_each(earlier) WHERE key = ANY (shown)),
                    (SELECT jsonb_object_agg(key, value) FROM jsonb_each(later) WHERE key = ANY (shown)));

                RETURN NULL;
            END $$;
            REVOKE ALL ON FUNCTION record_access_change() FROM PUBLIC;
            SQL);

        foreach (self::SHOWN as $table => [$events, $columns]) {
            DB::unprepared("CREATE TRIGGER {$table}_record_access AFTER {$events} ON {$table} FOR EACH ROW EXECUTE FUNCTION record_access_change('{$columns}')");
        }
    }

    /** Stops recording. What was recorded stays. */
    public function down(): void
    {
        DB::unprepared("SET LOCAL lock_timeout = '10s'");

        foreach (array_keys(self::SHOWN) as $table) {
            DB::unprepared("DROP TRIGGER {$table}_record_access ON {$table}");
        }

        DB::unprepared('DROP FUNCTION record_access_change()');
    }
};
