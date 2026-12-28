<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * From now on, PostgreSQL checks who may change users, passwords, roles, branches, workflows and the like. The rules are
 * those of the application, for the person who is signed in. The owner's role is not bound by them. Passwords can no longer
 * be read by the application's role. See docs/iam-architecture.md.
 */
return new class extends Migration
{
    /** The tables that a permission for the whole organization is enough for. */
    private const FOR_THE_ORGANIZATION = [
        'approval_workflows' => 'approval_workflows.manage',
        'approval_workflow_versions' => 'approval_workflows.manage',
        'approval_workflow_steps' => 'approval_workflows.manage',
        'assistance_types' => 'assistance_types.manage',
    ];

    public function up(): void
    {
        $app = $this->quote((string) config('database.connections.pgsql.username'));

        DB::unprepared("SET LOCAL lock_timeout = '10s'; LOCK TABLE users, user_passwords IN ACCESS EXCLUSIVE MODE");
        $this->forEachTenant(function (string $tenantId) {
            if (DB::table('users')->leftJoin('user_passwords', 'user_id', '=', 'users.id')->whereRaw('password_hash IS DISTINCT FROM password')->exists()) {
                throw new RuntimeException("Nothing was changed: the kept passwords of the organization {$tenantId} are not those of its users. Find out why first.");
            }
        });

        DB::unprepared(<<<SQL
            -- Whoever is a member of the owner's role, such as an administrator of the database, is not bound.
            CREATE OR REPLACE FUNCTION access_rules_apply() RETURNS boolean LANGUAGE sql SET search_path = public, pg_temp AS \$\$
                SELECT NOT pg_has_role(session_user, relowner, 'MEMBER') FROM pg_class WHERE oid = 'public.users'::regclass
            \$\$;

            -- Who is changing something of this organization. Refuses if nobody is signed in to it.
            CREATE OR REPLACE FUNCTION acting_person(tenant uuid) RETURNS uuid LANGUAGE plpgsql SET search_path = public, pg_temp AS \$\$
            DECLARE
                person uuid := current_actor();
            BEGIN
                -- Another level could hide that someone signed out or lost a right.
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE insufficient_privilege USING MESSAGE = 'Access can only be changed at the isolation level "read committed".';
                ELSIF person IS NULL OR tenant IS DISTINCT FROM NULLIF(current_setting('app.current_tenant_id', true), '')::uuid THEN
                    RAISE insufficient_privilege USING MESSAGE = 'Nobody is signed in who could change this.';
                END IF;

                RETURN person;
            END \$\$;

            -- In any branch, unlike user_may(), which with no branch asks for the whole organization.
            CREATE OR REPLACE FUNCTION holds_permission_id(tenant uuid, person uuid, wanted uuid) RETURNS boolean LANGUAGE sql SET search_path = public, pg_temp AS \$\$
                SELECT EXISTS (SELECT 1 FROM users u
                    JOIN user_roles ur ON ur.tenant_id = u.tenant_id AND ur.user_id = u.id
                    JOIN roles r ON r.tenant_id = ur.tenant_id AND r.id = ur.role_id AND r.is_active
                    JOIN role_permissions rp ON rp.tenant_id = r.tenant_id AND rp.role_id = r.id AND rp.permission_id = wanted
                    WHERE u.tenant_id = tenant AND u.id = person AND u.is_active)
            \$\$;

            CREATE OR REPLACE FUNCTION holds_permission(tenant uuid, person uuid, wanted text) RETURNS boolean LANGUAGE sql SET search_path = public, pg_temp AS \$\$
                SELECT holds_permission_id(tenant, person, (SELECT id FROM permissions WHERE code = wanted))
            \$\$;

            CREATE OR REPLACE FUNCTION holds_all_of_role(tenant uuid, person uuid, subject uuid) RETURNS boolean LANGUAGE sql SET search_path = public, pg_temp AS \$\$
                SELECT NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.tenant_id = tenant AND rp.role_id = subject
                    AND holds_permission_id(tenant, person, rp.permission_id) IS NOT TRUE)
            \$\$;

            CREATE OR REPLACE FUNCTION reaches_branch(tenant uuid, person uuid, branch uuid) RETURNS boolean LANGUAGE sql SET search_path = public, pg_temp AS \$\$
                SELECT EXISTS (SELECT 1 FROM users u JOIN branches b ON b.tenant_id = u.tenant_id AND b.id = branch
                    WHERE u.tenant_id = tenant AND u.id = person AND u.is_active AND (u.organization_wide_access
                        OR EXISTS (SELECT 1 FROM user_branch_access a WHERE a.tenant_id = tenant AND a.user_id = person AND a.branch_id = b.id)))
            \$\$;

            -- Whether the person's own access covers all of the other's. The same as AccessControl::covers().
            CREATE OR REPLACE FUNCTION covers_person(tenant uuid, person uuid, other uuid) RETURNS boolean LANGUAGE sql SET search_path = public, pg_temp AS \$\$
                SELECT EXISTS (SELECT 1 FROM users me JOIN users them ON them.tenant_id = me.tenant_id AND them.id = other
                    WHERE me.tenant_id = tenant AND me.id = person AND me.is_active
                    -- Permissions of inactive roles count, because the role can be activated again.
                    AND NOT EXISTS (SELECT 1 FROM user_roles ur WHERE ur.tenant_id = tenant AND ur.user_id = other AND holds_all_of_role(tenant, person, ur.role_id) IS NOT TRUE)
                    AND (me.organization_wide_access OR NOT them.organization_wide_access
                        -- Someone without any branch belongs to the organization, not to a branch manager.
                        AND (them.branch_id IS NOT NULL OR EXISTS (SELECT 1 FROM user_branch_access a WHERE a.tenant_id = tenant AND a.user_id = other))
                        AND (them.branch_id IS NULL OR reaches_branch(tenant, person, them.branch_id))
                        AND NOT EXISTS (SELECT 1 FROM user_branch_access a WHERE a.tenant_id = tenant AND a.user_id = other AND reaches_branch(tenant, person, a.branch_id) IS NOT TRUE)))
            \$\$;

            -- Without one nobody can sign in, so the person is still being created. Says nothing about the password itself.
            CREATE OR REPLACE FUNCTION has_password(tenant uuid, person uuid) RETURNS boolean LANGUAGE sql SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
                SELECT EXISTS (SELECT 1 FROM user_passwords WHERE tenant_id = tenant AND user_id = person)
            \$\$;

            CREATE OR REPLACE FUNCTION check_user_change() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS \$\$
            DECLARE
                actor uuid;
                is_allowed boolean := true;
            BEGIN
                IF NOT access_rules_apply() THEN
                    RETURN NEW;
                END IF;

                actor := acting_person(NEW.tenant_id);

                IF TG_OP = 'INSERT' THEN
                    is_allowed := holds_permission(NEW.tenant_id, actor, 'users.create') AND NOT NEW.organization_wide_access
                        AND (NEW.branch_id IS NULL OR reaches_branch(NEW.tenant_id, actor, NEW.branch_id));
                ELSE
                    IF (NEW.name, NEW.email, NEW.branch_id) IS DISTINCT FROM (OLD.name, OLD.email, OLD.branch_id) THEN
                        is_allowed := holds_permission(NEW.tenant_id, actor, 'users.update')
                            AND (NEW.branch_id IS NULL OR NEW.branch_id IS NOT DISTINCT FROM OLD.branch_id OR reaches_branch(NEW.tenant_id, actor, NEW.branch_id));
                    END IF;

                    IF NEW.is_active IS DISTINCT FROM OLD.is_active THEN
                        is_allowed := is_allowed AND NEW.id <> actor AND holds_permission(NEW.tenant_id, actor, 'users.deactivate');
                    END IF;

                    IF NEW.organization_wide_access IS DISTINCT FROM OLD.organization_wide_access THEN
                        is_allowed := is_allowed AND NEW.id <> actor AND user_may(NEW.tenant_id, actor, 'branches.assign', NULL);
                    END IF;

                    is_allowed := is_allowed AND covers_person(NEW.tenant_id, actor, NEW.id);
                END IF;

                IF is_allowed IS NOT TRUE THEN
                    RAISE insufficient_privilege USING MESSAGE = 'The person who is signed in may not change this user in this way.';
                END IF;

                RETURN NEW;
            END \$\$;
            CREATE TRIGGER users_check_access BEFORE INSERT OR UPDATE OF id, tenant_id, branch_id, name, email, is_active, organization_wide_access ON users
                FOR EACH ROW EXECUTE FUNCTION check_user_change();

            CREATE OR REPLACE FUNCTION check_user_role_change() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS \$\$
            DECLARE
                subject user_roles%ROWTYPE := CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                actor uuid;
            BEGIN
                IF NOT access_rules_apply() THEN
                    RETURN subject;
                END IF;

                actor := acting_person(subject.tenant_id);

                IF (subject.user_id <> actor AND holds_permission(subject.tenant_id, actor, 'roles.assign') AND covers_person(subject.tenant_id, actor, subject.user_id)
                    AND holds_all_of_role(subject.tenant_id, actor, subject.role_id)) IS NOT TRUE THEN
                    RAISE insufficient_privilege USING MESSAGE = 'The person who is signed in may not give or take away this role.';
                END IF;

                RETURN subject;
            END \$\$;
            CREATE TRIGGER user_roles_check_access BEFORE INSERT OR UPDATE OR DELETE ON user_roles FOR EACH ROW EXECUTE FUNCTION check_user_role_change();

            CREATE OR REPLACE FUNCTION check_user_branch_change() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS \$\$
            DECLARE
                subject user_branch_access%ROWTYPE := CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                actor uuid;
            BEGIN
                IF NOT access_rules_apply() THEN
                    RETURN subject;
                END IF;

                actor := acting_person(subject.tenant_id);

                IF (subject.user_id <> actor AND reaches_branch(subject.tenant_id, actor, subject.branch_id)
                    AND (holds_permission(subject.tenant_id, actor, 'branches.assign') AND covers_person(subject.tenant_id, actor, subject.user_id)
                        -- Whoever creates a person places them. The password that completes it checks the result.
                        OR TG_OP = 'INSERT' AND holds_permission(subject.tenant_id, actor, 'users.create') AND NOT has_password(subject.tenant_id, subject.user_id))) IS NOT TRUE THEN
                    RAISE insufficient_privilege USING MESSAGE = 'The person who is signed in may not give or take away this branch.';
                END IF;

                RETURN subject;
            END \$\$;
            CREATE TRIGGER user_branch_access_check_access BEFORE INSERT OR UPDATE OR DELETE ON user_branch_access FOR EACH ROW EXECUTE FUNCTION check_user_branch_change();

            -- Roles count in every branch, so changing one needs access to the whole organization. System roles have their own policies.
            CREATE OR REPLACE FUNCTION check_role_change() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS \$\$
            DECLARE
                subject roles%ROWTYPE := CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                actor uuid;
            BEGIN
                IF NOT access_rules_apply() THEN
                    RETURN subject;
                END IF;

                actor := acting_person(subject.tenant_id);

                IF (user_may(subject.tenant_id, actor, 'roles.manage', NULL) AND holds_all_of_role(subject.tenant_id, actor, subject.id)) IS NOT TRUE THEN
                    RAISE insufficient_privilege USING MESSAGE = 'The person who is signed in may not change this role.';
                END IF;

                RETURN subject;
            END \$\$;
            CREATE TRIGGER roles_check_access BEFORE INSERT OR UPDATE OR DELETE ON roles FOR EACH ROW EXECUTE FUNCTION check_role_change();

            CREATE OR REPLACE FUNCTION check_role_permission_change() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS \$\$
            DECLARE
                subject role_permissions%ROWTYPE := CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                actor uuid;
            BEGIN
                IF NOT access_rules_apply() THEN
                    RETURN subject;
                END IF;

                actor := acting_person(subject.tenant_id);

                IF (user_may(subject.tenant_id, actor, 'roles.manage', NULL) AND holds_all_of_role(subject.tenant_id, actor, subject.role_id)
                    AND holds_permission_id(subject.tenant_id, actor, subject.permission_id)) IS NOT TRUE THEN
                    RAISE insufficient_privilege USING MESSAGE = 'The person who is signed in may not change what this role permits.';
                END IF;

                RETURN subject;
            END \$\$;
            CREATE TRIGGER role_permissions_check_access BEFORE INSERT OR UPDATE OR DELETE ON role_permissions FOR EACH ROW EXECUTE FUNCTION check_role_permission_change();

            -- The argument is the permission, which is needed for the whole organization.
            CREATE OR REPLACE FUNCTION check_organization_change() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS \$\$
            DECLARE
                tenant uuid := CASE WHEN TG_OP = 'DELETE' THEN OLD.tenant_id ELSE NEW.tenant_id END;
                actor uuid;
            BEGIN
                IF access_rules_apply() THEN
                    actor := acting_person(tenant);

                    IF user_may(tenant, actor, TG_ARGV[0], NULL) IS NOT TRUE THEN
                        RAISE insufficient_privilege USING MESSAGE = 'The person who is signed in may not change this for the organization.';
                    END IF;

                    IF TG_TABLE_NAME = 'approval_workflow_versions' THEN
                        IF NEW.published_by_user_id IS NOT NULL AND NEW.published_by_user_id <> actor THEN
                            RAISE insufficient_privilege USING MESSAGE = 'Only the person who is signed in can be named as the one who published this.';
                        END IF;
                    END IF;
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END \$\$;

            -- The branch decides who approves. The argument is the permission, which is needed in both branches.
            CREATE OR REPLACE FUNCTION check_branch_move() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS \$\$
            DECLARE
                actor uuid;
            BEGIN
                IF access_rules_apply() THEN
                    actor := acting_person(NEW.tenant_id);

                    IF (user_may(NEW.tenant_id, actor, TG_ARGV[0], OLD.branch_id) AND user_may(NEW.tenant_id, actor, TG_ARGV[0], NEW.branch_id)) IS NOT TRUE THEN
                        RAISE insufficient_privilege USING MESSAGE = 'The person who is signed in may not move this to that branch.';
                    END IF;
                END IF;

                RETURN NEW;
            END \$\$;
            CREATE TRIGGER families_check_move BEFORE UPDATE OF branch_id ON families
                FOR EACH ROW WHEN (OLD.branch_id IS DISTINCT FROM NEW.branch_id) EXECUTE FUNCTION check_branch_move('families.update');
            CREATE TRIGGER beneficiaries_check_move BEFORE UPDATE OF branch_id ON beneficiaries
                FOR EACH ROW WHEN (OLD.branch_id IS DISTINCT FROM NEW.branch_id) EXECUTE FUNCTION check_branch_move('beneficiaries.update');

            CREATE OR REPLACE FUNCTION check_account_assignment_change() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS \$\$
            DECLARE
                actor uuid;
            BEGIN
                IF access_rules_apply() THEN
                    actor := acting_person(NEW.tenant_id);

                    IF (CASE WHEN TG_OP = 'INSERT' THEN NEW.assigned_by_user_id ELSE NEW.ended_by_user_id END = actor
                        AND user_may(NEW.tenant_id, actor, 'financial_accounts.manage',
                            (SELECT branch_id FROM financial_accounts WHERE tenant_id = NEW.tenant_id AND id = NEW.financial_account_id))) IS NOT TRUE THEN
                        RAISE insufficient_privilege USING MESSAGE = 'The person who is signed in may not change who uses this account.';
                    END IF;
                END IF;

                RETURN NEW;
            END \$\$;
            CREATE TRIGGER financial_account_assignments_check_access BEFORE INSERT OR UPDATE ON financial_account_assignments
                FOR EACH ROW EXECUTE FUNCTION check_account_assignment_change();

            -- The only way to set a password. The first one completes a new user.
            CREATE OR REPLACE FUNCTION set_password(person uuid, new_hash text) RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
            DECLARE
                tenant uuid := NULLIF(current_setting('app.current_tenant_id', true), '')::uuid;
                actor uuid;
            BEGIN
                -- Whoever is signing in as this person waits, and then has the wrong password.
                PERFORM 1 FROM users WHERE tenant_id = tenant AND id = person FOR NO KEY UPDATE;

                IF access_rules_apply() THEN
                    actor := acting_person(tenant);

                    IF (holds_permission(tenant, actor, CASE WHEN has_password(tenant, person) THEN 'users.update' ELSE 'users.create' END)
                        AND covers_person(tenant, actor, person)) IS NOT TRUE THEN
                        RAISE insufficient_privilege USING MESSAGE = 'The person who is signed in may not set the password of this user.';
                    END IF;
                END IF;

                IF (new_hash ~ '^[\$](2y|argon2id?)[\$]') IS NOT TRUE THEN
                    RAISE check_violation USING MESSAGE = 'This is not the hash of a password.';
                END IF;

                INSERT INTO user_passwords (user_id, tenant_id, password_hash) VALUES (person, tenant, new_hash)
                    ON CONFLICT (user_id) DO UPDATE SET password_hash = EXCLUDED.password_hash, changed_at = now();
                -- Whoever changes their own password stays signed in where they did it.
                UPDATE user_sign_ins SET ended_at = clock_timestamp()
                WHERE tenant_id = tenant AND user_id = person AND ended_at IS NULL AND secret_hash IS DISTINCT FROM presented_sign_in();
            END \$\$;

            DROP TRIGGER users_password_and_sign_ins ON users;
            DROP FUNCTION keep_password_and_sign_ins();
            CREATE OR REPLACE FUNCTION end_sign_ins_of_inactive() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
            BEGIN
                -- Another organization may have been set within the same statement. Nothing would be found then, and nothing ended.
                IF NEW.tenant_id IS DISTINCT FROM NULLIF(current_setting('app.current_tenant_id', true), '')::uuid THEN
                    RAISE insufficient_privilege USING MESSAGE = 'The organization of this user is not the one that is set.';
                END IF;

                -- For good: activating the person again does not bring the old ones back.
                UPDATE user_sign_ins SET ended_at = clock_timestamp() WHERE tenant_id = NEW.tenant_id AND user_id = NEW.id AND ended_at IS NULL;

                RETURN NULL;
            END \$\$;
            CREATE TRIGGER users_end_sign_ins AFTER UPDATE OF is_active ON users
                FOR EACH ROW WHEN (NOT NEW.is_active) EXECUTE FUNCTION end_sign_ins_of_inactive();

            REVOKE ALL ON FUNCTION set_password(uuid, text), has_password(uuid, uuid), end_sign_ins_of_inactive() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION set_password(uuid, text), has_password(uuid, uuid) TO {$app};

            -- user_passwords has every one of them.
            ALTER TABLE users DROP COLUMN password;
            REVOKE INSERT, UPDATE ON users, roles FROM {$app};
            GRANT INSERT (id, tenant_id, branch_id, name, email, is_active, organization_wide_access, created_at, updated_at),
                UPDATE (branch_id, name, email, is_active, organization_wide_access, updated_at) ON users TO {$app};
            GRANT INSERT (id, tenant_id, name, code, description, is_system, is_active, created_at, updated_at),
                UPDATE (name, description, is_active, updated_at) ON roles TO {$app};
            SQL);

        foreach (self::FOR_THE_ORGANIZATION as $table => $permission) {
            DB::unprepared("CREATE TRIGGER {$table}_check_access BEFORE INSERT OR UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION check_organization_change('{$permission}')");
        }
    }

    /** Removes the rules, so all gaps they close are open again, and gives the passwords back to the version before. */
    public function down(): void
    {
        $app = $this->quote((string) config('database.connections.pgsql.username'));

        DB::unprepared("SET LOCAL lock_timeout = '10s'; LOCK TABLE users, user_passwords IN ACCESS EXCLUSIVE MODE; ALTER TABLE users ADD COLUMN password varchar(255)");
        // A user who was never given a password gets one that fits nothing.
        $this->forEachTenant(fn () => DB::statement("UPDATE users SET password = COALESCE((SELECT password_hash FROM user_passwords WHERE user_id = users.id), '!')"));
        $this->forEachTenant(fn () => DB::statement('INSERT INTO user_passwords (user_id, tenant_id, password_hash) SELECT id, tenant_id, password FROM users ON CONFLICT DO NOTHING'));

        foreach (array_keys(self::FOR_THE_ORGANIZATION) as $table) {
            DB::unprepared("DROP TRIGGER {$table}_check_access ON {$table}");
        }

        DB::unprepared(<<<SQL
            DROP TRIGGER users_check_access ON users;
            DROP TRIGGER users_end_sign_ins ON users;
            DROP TRIGGER user_roles_check_access ON user_roles;
            DROP TRIGGER user_branch_access_check_access ON user_branch_access;
            DROP TRIGGER roles_check_access ON roles;
            DROP TRIGGER role_permissions_check_access ON role_permissions;
            DROP TRIGGER families_check_move ON families;
            DROP TRIGGER beneficiaries_check_move ON beneficiaries;
            DROP TRIGGER financial_account_assignments_check_access ON financial_account_assignments;
            DROP FUNCTION check_account_assignment_change(), check_branch_move(), check_organization_change(), check_role_permission_change(), check_role_change(),
                check_user_branch_change(), check_user_role_change(), check_user_change(), end_sign_ins_of_inactive(), set_password(uuid, text), has_password(uuid, uuid),
                covers_person(uuid, uuid, uuid), reaches_branch(uuid, uuid, uuid), holds_all_of_role(uuid, uuid, uuid), holds_permission(uuid, uuid, text),
                holds_permission_id(uuid, uuid, uuid), acting_person(uuid), access_rules_apply();

            ALTER TABLE users ALTER COLUMN password SET NOT NULL;
            REVOKE INSERT, UPDATE ON users, roles FROM {$app};
            GRANT INSERT, UPDATE ON users, roles TO {$app};

            -- As in the migration that added it.
            CREATE OR REPLACE FUNCTION keep_password_and_sign_ins() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
            BEGIN
                -- Another organization may have been set within the same statement. Nothing would be found then, and nothing ended.
                IF NEW.tenant_id IS DISTINCT FROM NULLIF(current_setting('app.current_tenant_id', true), '')::uuid THEN
                    RAISE insufficient_privilege USING MESSAGE = 'The organization of this user is not the one that is set.';
                END IF;

                IF TG_OP = 'INSERT' THEN
                    INSERT INTO user_passwords (user_id, tenant_id, password_hash) VALUES (NEW.id, NEW.tenant_id, NEW.password);

                    RETURN NULL;
                END IF;

                IF NEW.password IS DISTINCT FROM OLD.password THEN
                    UPDATE user_passwords SET password_hash = NEW.password, changed_at = now() WHERE tenant_id = NEW.tenant_id AND user_id = NEW.id;
                    -- Whoever changes their own password stays signed in where they did it.
                    UPDATE user_sign_ins SET ended_at = clock_timestamp()
                    WHERE tenant_id = NEW.tenant_id AND user_id = NEW.id AND ended_at IS NULL AND secret_hash IS DISTINCT FROM presented_sign_in();
                END IF;

                -- For good: activating the person again does not bring the old ones back.
                IF NOT NEW.is_active THEN
                    UPDATE user_sign_ins SET ended_at = clock_timestamp() WHERE tenant_id = NEW.tenant_id AND user_id = NEW.id AND ended_at IS NULL;
                END IF;

                RETURN NULL;
            END \$\$;
            CREATE TRIGGER users_password_and_sign_ins AFTER INSERT OR UPDATE OF password, is_active ON users
                FOR EACH ROW EXECUTE FUNCTION keep_password_and_sign_ins();
            REVOKE ALL ON FUNCTION keep_password_and_sign_ins() FROM PUBLIC;
            SQL);
    }

    private function quote(string $role): string
    {
        return '"'.str_replace('"', '""', $role).'"';
    }

    /** Row-level security also binds the owner, so tenants are handled one at a time. */
    private function forEachTenant(callable $callback): void
    {
        $present = DB::scalar("select current_setting('app.current_tenant_id', true)");

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::select("select set_config('app.current_tenant_id', ?, true)", [$tenantId]);
            $callback($tenantId);
        }

        DB::select("select set_config('app.current_tenant_id', ?, true)", [$present ?? '']);
    }
};
