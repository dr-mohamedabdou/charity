<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lets PostgreSQL know who is signed in, by a secret that only the session has. Whoever can run SQL as the application's
 * role can neither read, guess nor create one. Nothing is refused because of it yet. See docs/iam-architecture.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        $app = $this->quote((string) config('database.connections.pgsql.username'));
        $auth = $this->authRole();

        DB::unprepared(<<<SQL
            -- Fail rather than make everyone wait behind this migration.
            SET LOCAL lock_timeout = '10s';

            -- The hashes, where the application's role cannot read them. For now it can still read and write users.password.
            CREATE TABLE user_passwords (
                user_id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                password_hash varchar(255) NOT NULL,
                changed_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
            );

            CREATE TABLE user_sign_ins (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                user_id uuid NOT NULL,
                -- Never the secret itself, so that neither a backup nor this table lets anyone in.
                secret_hash bytea NOT NULL UNIQUE CHECK (octet_length(secret_hash) = 32),
                created_at timestamptz NOT NULL DEFAULT now(),
                expires_at timestamptz NOT NULL,
                ended_at timestamptz,
                FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
            );
            CREATE INDEX idx_user_sign_ins_open ON user_sign_ins (tenant_id, user_id) WHERE ended_at IS NULL;

            -- No privileges for any other role: only the functions below reach these tables.
            ALTER TABLE user_passwords ENABLE ROW LEVEL SECURITY;
            ALTER TABLE user_passwords FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON user_passwords USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);
            ALTER TABLE user_sign_ins ENABLE ROW LEVEL SECURITY;
            ALTER TABLE user_sign_ins FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON user_sign_ins USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

            CREATE OR REPLACE FUNCTION presented_sign_in() RETURNS bytea LANGUAGE sql STABLE SET search_path = public, pg_temp AS \$\$
                SELECT sha256(convert_to(NULLIF(current_setting('app.sign_in', true), ''), 'UTF8'))
            \$\$;

            -- Who is signed in, or null. The setting may hold anything: only a secret that was given out names a person.
            CREATE OR REPLACE FUNCTION current_actor() RETURNS uuid LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
                SELECT s.user_id FROM user_sign_ins s
                JOIN users u ON u.tenant_id = s.tenant_id AND u.id = s.user_id AND u.is_active
                JOIN tenants t ON t.id = s.tenant_id AND t.status = 'active'
                WHERE s.secret_hash = presented_sign_in() AND s.ended_at IS NULL AND s.expires_at > now()
                    AND s.tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid
            \$\$;

            CREATE OR REPLACE FUNCTION end_sign_in() RETURNS void LANGUAGE sql SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
                UPDATE user_sign_ins SET ended_at = clock_timestamp() WHERE secret_hash = presented_sign_in() AND ended_at IS NULL
            \$\$;

            CREATE OR REPLACE FUNCTION find_password(address text) RETURNS TABLE (user_id uuid, password_hash text)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
                SELECT u.id, p.password_hash FROM users u JOIN user_passwords p ON p.tenant_id = u.tenant_id AND p.user_id = u.id
                WHERE u.tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid AND u.email = address AND u.is_active
            \$\$;

            -- False if the password was changed, or the person deactivated, since the password was checked.
            CREATE OR REPLACE FUNCTION open_sign_in(person uuid, checked_hash text, new_secret_hash bytea) RETURNS boolean
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
            DECLARE
                tenant uuid := NULLIF(current_setting('app.current_tenant_id', true), '')::uuid;
            BEGIN
                -- Waits for whoever is changing this person; what follows then sees the change.
                PERFORM 1 FROM users WHERE tenant_id = tenant AND id = person AND is_active FOR NO KEY UPDATE;

                IF NOT FOUND OR NOT EXISTS (SELECT 1 FROM tenants WHERE id = tenant AND status = 'active')
                    OR NOT EXISTS (SELECT 1 FROM user_passwords WHERE tenant_id = tenant AND user_id = person AND password_hash = checked_hash) THEN
                    RETURN false;
                END IF;

                INSERT INTO user_sign_ins (tenant_id, user_id, secret_hash, expires_at) VALUES (tenant, person, new_secret_hash, now() + interval '12 hours');
                UPDATE users SET last_login_at = now() WHERE tenant_id = tenant AND id = person;

                RETURN true;
            END \$\$;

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

            REVOKE ALL ON FUNCTION presented_sign_in(), current_actor(), end_sign_in(), find_password(text), open_sign_in(uuid, text, bytea), keep_password_and_sign_ins() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION current_actor(), end_sign_in() TO {$app};
            GRANT EXECUTE ON FUNCTION find_password(text), open_sign_in(uuid, text, bytea) TO {$auth};
            SQL);

        // After the trigger, whose creation keeps others from changing users until this is committed.
        $this->forEachTenant(fn () => DB::statement('INSERT INTO user_passwords (user_id, tenant_id, password_hash) SELECT id, tenant_id, password FROM users'));
    }

    /** Loses no password, because users.password has them all. Everyone has to sign in again. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            -- Everyone who reads users would wait behind this.
            SET LOCAL lock_timeout = '10s';

            DROP TRIGGER users_password_and_sign_ins ON users;
            DROP FUNCTION keep_password_and_sign_ins(), open_sign_in(uuid, text, bytea), find_password(text), end_sign_in(), current_actor(), presented_sign_in();
            DROP TABLE user_sign_ins, user_passwords;
            SQL);
    }

    /** The quoted role that signs people in. No other may be able to act as it, nor it as any other. A later migration calls this too. */
    public function authRole(): string
    {
        $name = (string) config('database.connections.pgsql_auth.username');
        $role = DB::selectOne("select rolsuper or rolbypassrls or rolcreaterole or rolcreatedb or rolreplication as unrestricted, pg_has_role(?::name, oid, 'member') as reachable, rolname = current_user as owner,
            exists (select 1 from pg_auth_members where member = pg_roles.oid) as has_others,
            -- Administrators can act as any role. A group counts through whoever can sign in as a member of it.
            exists (select 1 from pg_roles other where other.rolcanlogin and not other.rolsuper and not other.rolcreaterole
                and other.oid <> pg_roles.oid and pg_has_role(other.oid, pg_roles.oid, 'member')) as has_members
            from pg_roles where rolname = ?", [config('database.connections.pgsql.username'), $name]);

        if ($role === null) {
            throw new RuntimeException("The role \"{$name}\", which signs people in, does not exist. Create it first, as docs/iam-architecture.md describes.");
        }

        if ($role->unrestricted || $role->reachable || $role->has_others || $role->has_members || $role->owner || $name === config('database.connections.pgsql_scanner.username')) {
            throw new RuntimeException("The role \"{$name}\", which signs people in, must have no special rights, be a member of no other role and have no members, and be separate from those of the application, the scanner and the owner.");
        }

        return $this->quote($name);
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
            $callback();
        }

        DB::select("select set_config('app.current_tenant_id', ?, true)", [$present ?? '']);
    }
};
