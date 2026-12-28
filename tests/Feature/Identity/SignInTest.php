<?php

namespace Tests\Feature\Identity;

use App\Domain\Identity\IdentityServiceProvider;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\SignIns;
use App\Domain\Identity\Services\UserService;
use App\Domain\Identity\SessionStorage;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantDatabaseContext;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use ReflectionProperty;
use RuntimeException;
use Tests\Feature\RunsConcurrently;

/** PostgreSQL knows who is signed in, and whoever can only run SQL as the runtime role cannot pretend to be anyone. */
class SignInTest extends IdentityTestCase
{
    use RunsConcurrently;

    private const A = 'http://charity-a.charity.test';

    private const MIGRATION = 'migrations/2027_01_13_000001_prove_who_is_signed_in.php';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createUser($this->tenantA, 'user@a.test', ['users.view'], ['A1']);
    }

    public function test_only_the_secret_of_an_open_sign_in_names_a_person(): void
    {
        $secret = $this->openSignIn($this->user);
        $this->assertSame($this->user->id, $this->actor($secret));
        $this->assertSame($this->admin->id, $this->actor($this->openSignIn($this->admin)));

        $signIn = $this->signIns()[0];
        $guesses = [
            'nothing' => null, 'empty' => '', 'the ID of the person' => $this->user->id, 'the ID of the sign-in' => $signIn->id,
            // What a backup holds.
            'the hash' => hash('sha256', $secret), 'the hash as stored' => '\x'.hash('sha256', $secret),
            'part of it' => substr($secret, 0, -1), 'more than it' => $secret.' ', 'other case' => strtoupper($secret), 'a random one' => bin2hex(random_bytes(32)),
        ];

        foreach ($guesses as $name => $guess) {
            $this->assertNull($this->actor($guess), $name);
        }

        $this->assertNull($this->actor($secret, $this->tenantB), 'another organization');
        $this->assertNull($this->withDatabaseTenant(null, fn () => $this->currentActor($secret)), 'no organization');
    }

    public function test_a_sign_in_lasts_for_one_transaction_only_where_it_is_presented(): void
    {
        $secret = $this->openSignIn($this->user);

        $this->actor($secret);
        $this->assertNull($this->actor(null));
        $this->assertSame('', (string) DB::scalar("select current_setting('app.sign_in', true)"));

        // Also in a snapshot, which cannot write.
        $context = $this->app->make(TenantDatabaseContext::class);
        $this->assertSame($this->user->id, $context->run($this->tenantA->id, fn () => $this->currentActor($secret), isSnapshot: true));
    }

    public function test_the_secret_is_stored_only_as_a_hash_and_ends_after_twelve_hours(): void
    {
        $secret = $this->openSignIn($this->user);
        $signIn = $this->signIns()[0];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret);
        $this->assertSame(hash('sha256', $secret), $signIn->hash);
        $this->assertSame('12:00:00', $signIn->lasts);
        $this->assertNotSame($secret, $this->openSignIn($this->user));

        $this->asOwner(fn (Connection $owner) => $owner->update("update user_sign_ins set expires_at = now() + interval '1 minute'"));
        $this->assertSame($this->user->id, $this->actor($secret));
        $this->asOwner(fn (Connection $owner) => $owner->update('update user_sign_ins set expires_at = now()'));
        $this->assertNull($this->actor($secret));
    }

    public function test_an_open_transaction_does_not_outlast_the_sign_in(): void
    {
        $secret = $this->openSignIn($this->user);
        $this->asOwner(fn (Connection $owner) => $owner->update("update user_sign_ins set expires_at = clock_timestamp() + interval '1 second'"));

        $this->withDatabaseTenant($this->tenantA, function () use ($secret) {
            $this->assertSame($this->user->id, $this->currentActor($secret));
            usleep(1_100_000);
            $this->assertNull(DB::scalar('select current_actor()'));
        });

        // Nor one that was ended meanwhile by someone else.
        $secret = $this->openSignIn($this->user);
        $this->withDatabaseTenant($this->tenantA, function () use ($secret) {
            $this->assertSame($this->user->id, $this->currentActor($secret));
            $this->asOwner(fn (Connection $owner) => $owner->update('update user_sign_ins set ended_at = now()'));
            $this->assertNull(DB::scalar('select current_actor()'));
        });
    }

    public function test_the_runtime_role_can_neither_read_nor_create_a_sign_in(): void
    {
        $this->openSignIn($this->user);
        $hash = $this->user->password;
        $attempts = [
            'select 1 from user_sign_ins', 'select 1 from user_passwords', 'delete from user_sign_ins', 'delete from user_passwords',
            'update user_sign_ins set ended_at = null', "update user_passwords set password_hash = 'x'",
            "insert into user_sign_ins (tenant_id, user_id, secret_hash, expires_at) values ('{$this->tenantA->id}', '{$this->admin->id}', sha256('x'), now() + interval '1 hour')",
            "select * from find_password('admin@a.test')", "select open_sign_in('{$this->user->id}', '{$hash}', sha256('x'))",
            'select presented_sign_in()', 'set local role charity_auth', 'alter table user_sign_ins disable row level security',
            "create or replace function current_actor() returns uuid language sql as 'select null::uuid'",
        ];

        foreach ($attempts as $sql) {
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::statement($sql)));
        }

        $privileges = $this->owner()->select("select grantee, table_name from information_schema.role_table_grants
            where table_name in ('user_sign_ins', 'user_passwords') and grantee <> current_user");
        $this->assertSame([], $privileges);
    }

    public function test_the_role_that_signs_people_in_can_do_nothing_else(): void
    {
        $auth = DB::connection('pgsql_auth');
        $username = $auth->getConfig('username');

        // No table, no view and no column of one.
        $this->assertSame([], $this->owner()->select("select relname from pg_class where relnamespace = 'public'::regnamespace and relkind in ('r', 'v', 'm', 'p')
            and (has_table_privilege('{$username}', oid, 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER') or has_any_column_privilege('{$username}', oid, 'SELECT, INSERT, UPDATE, REFERENCES'))"));
        $this->assertSame(['find_password', 'open_sign_in'], array_column($auth->select("select proname from pg_proc
            where pronamespace = 'public'::regnamespace and prosecdef and has_function_privilege(oid, 'EXECUTE') order by proname"), 'proname'));
        $this->assertSame([false, false, false, false], array_values((array) $auth->selectOne("select rolsuper, rolbypassrls,
            has_schema_privilege('public', 'CREATE'), has_database_privilege(current_database(), 'TEMP') from pg_roles where rolname = current_user")));

        // It sees one organization at a time, like any other role.
        $find = fn (?Tenant $tenant) => $auth->transaction(function () use ($auth, $tenant) {
            $auth->select("select set_config('app.current_tenant_id', ?, true)", [$tenant?->id ?? '']);

            return $auth->select("select * from find_password('user@a.test')");
        });
        $this->assertCount(1, $find($this->tenantA));
        $this->assertSame([], $find($this->tenantB));
        $this->assertSame([], $find(null));
    }

    public function test_functions_with_the_owners_rights_are_closed_and_have_a_fixed_path(): void
    {
        $functions = $this->owner()->select("select proname, prosecdef, array_to_string(proconfig, ',') as settings, exists (
                select 1 from aclexplode(coalesce(proacl, acldefault('f', proowner))) a where a.grantee = 0) as is_public
            from pg_proc where proname in ('presented_sign_in', 'current_actor', 'end_sign_in', 'find_password', 'open_sign_in', 'set_password', 'has_password',
                'end_sign_ins_of_inactive', 'record_access_change') order by proname");

        $this->assertCount(9, $functions);
        foreach ($functions as $function) {
            $this->assertSame([$function->proname !== 'presented_sign_in', 'search_path=public, pg_temp', false], [$function->prosecdef, $function->settings, $function->is_public], $function->proname);
        }
    }

    public function test_deactivating_ends_every_sign_in_for_good(): void
    {
        $secrets = [$this->openSignIn($this->user), $this->openSignIn($this->user)];
        $others = $this->openSignIn($this->admin);
        $users = $this->app->make(UserService::class);

        $this->asTenant($this->tenantA, fn () => $users->deactivate($this->admin, $this->user));
        $this->assertNull($this->actor($secrets[0]));
        $this->assertNull($this->openSignIn($this->user));
        $this->assertSame(0, $this->asOwner(fn (Connection $owner) => $owner->table('user_sign_ins')->where('user_id', $this->user->id)->whereNull('ended_at')->count()));
        // Also without the other safeguards: no password to check, and nobody even if a sign-in had stayed open.
        $this->assertNull($this->app->make(SignIns::class)->findPassword($this->tenantA->id, $this->user->email));
        $this->asOwner(fn (Connection $owner) => $owner->update('update user_sign_ins set ended_at = null where user_id = ?', [$this->user->id]));
        $this->assertNull($this->actor($secrets[0]));
        $this->asOwner(fn (Connection $owner) => $owner->update('update user_sign_ins set ended_at = now() where user_id = ?', [$this->user->id]));

        $this->asTenant($this->tenantA, fn () => $users->reactivate($this->admin, $this->user));
        $this->assertNull($this->actor($secrets[0]));
        $this->assertNull($this->actor($secrets[1]));
        $this->assertSame($this->admin->id, $this->actor($others));
        $this->assertSame($this->user->id, $this->actor($this->openSignIn($this->user)));
    }

    public function test_a_new_password_ends_the_sign_ins_but_the_one_that_changed_it(): void
    {
        [$here, $elsewhere, $others] = [$this->openSignIn($this->user), $this->openSignIn($this->user), $this->openSignIn($this->admin)];
        $change = fn (?string $secret, string $password) => $this->withDatabaseTenant($this->tenantA, function () use ($secret, $password) {
            $this->currentActor($secret);
            $this->app->make(SignIns::class)->setPassword($this->user, $password);
        });

        $this->prepare($this->tenantA, fn () => $this->attachRole($this->user, $this->createRole('changes', ['users.update'])));
        $change($here, 'a brand new password');
        $this->assertSame([$this->user->id, null, $this->admin->id], [$this->actor($here), $this->actor($elsewhere), $this->actor($others)]);

        // Someone else's own sign-in protects nobody's.
        $change($others, 'yet another password');
        $this->assertSame([null, $this->admin->id], [$this->actor($here), $this->actor($others)]);
    }

    public function test_other_changes_end_nothing(): void
    {
        $secret = $this->openSignIn($this->user);

        $this->asTenant($this->tenantA, fn () => $this->app->make(UserService::class)->update($this->admin, $this->user->fresh(), ['name' => 'New name']));

        $this->assertSame($this->user->id, $this->actor($secret));
    }

    public function test_deactivating_with_another_organization_set_is_refused(): void
    {
        $secret = $this->openSignIn($this->user);

        // Nothing would be found to end, if the same statement could set another one.
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->prepare($this->tenantA, fn () => DB::update(
            "with changed as (update users set is_active = false where id = ? returning id)
             select set_config('app.current_tenant_id', ?, true) from changed", [$this->user->id, $this->tenantB->id],
        )));
        $this->assertSame($this->user->id, $this->actor($secret));
    }

    public function test_signing_in_opens_exactly_one_and_signing_out_ends_it(): void
    {
        $this->login()->assertNoContent();
        $secret = session(SignIns::SESSION_KEY);
        $this->assertSame($this->user->id, $this->actor($secret));
        $this->assertCount(1, $this->signIns());

        // A copy of the session does not help either after signing out.
        $this->postJson(self::A.'/logout')->assertNoContent();
        $this->assertNull(session(SignIns::SESSION_KEY));
        $this->assertNull($this->actor($secret));
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user)->withSession([SignIns::SESSION_KEY => $secret])->getJson(self::A.'/me')->assertUnauthorized();
    }

    /** Hashing it again would be a new password, which ends the sign-in that is being opened. */
    public function test_signing_in_works_with_a_password_of_another_strength(): void
    {
        $hash = password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 5]);
        $this->assertTrue(Hash::needsRehash($hash));
        $this->asOwner(fn (Connection $owner) => $owner->select('select set_password(?, ?)', [$this->user->id, $hash]));

        $this->login()->assertNoContent();
        $this->app['auth']->forgetGuards();

        $this->getJson(self::A.'/me')->assertOk();
    }

    public function test_sessions_cannot_be_kept_where_the_secret_would_be_exposed(): void
    {
        $provider = new IdentityServiceProvider($this->app);
        $console = new ReflectionProperty($this->app, 'isRunningInConsole');
        $this->assertStringContainsString("env('SESSION_DRIVER', 'file')", file_get_contents(config_path('session.php')));

        // The driver, and the store of the cache that those of the cache use.
        config(['cache.stores.second' => ['driver' => 'redis']]);
        foreach ([['file', null], ['redis', null], ['memcached', null], ['redis', 'second'], ['file', 'database']] as [$driver, $store]) {
            config(['session.driver' => $driver, 'session.store' => $store]);
            SessionStorage::ensurePrivate();
        }

        foreach ([['database', null], ['cookie', null], ['dynamodb', null], [null, null], ['redis', 'database'], ['memcached', 'database'], ['redis', 'unknown'],
            ['redis', 'memcached'], ['memcached', 'redis']] as [$driver, $store]) {
            config(['session.driver' => $driver, 'session.store' => $store]);
            // Artisan must work, to be able to clear a stored configuration.
            $console->setValue($this->app, true);
            $provider->boot();
            $console->setValue($this->app, false);

            try {
                $provider->boot();
                $this->fail("Accepted {$driver} {$store}.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('SESSION_DRIVER', $e->getMessage());
            }
        }

        $console->setValue($this->app, true);
    }

    public function test_signing_in_again_ends_the_earlier_sign_in(): void
    {
        $this->login()->assertNoContent();
        $first = session(SignIns::SESSION_KEY);

        $this->login('admin@a.test')->assertNoContent();

        $this->assertNull($this->actor($first));
        $this->assertSame($this->admin->id, $this->actor(session(SignIns::SESSION_KEY)));
    }

    public function test_a_failed_sign_in_opens_nothing(): void
    {
        $this->login(password: 'wrong password')->assertUnprocessable();
        $this->login('nobody@a.test')->assertUnprocessable();

        $this->assertSame([], $this->signIns());
        $this->assertNull(session(SignIns::SESSION_KEY));
        $this->asTenant($this->tenantA, fn () => $this->assertNull($this->user->fresh()->last_login_at));
    }

    public function test_postgresql_knows_the_person_during_a_request(): void
    {
        Route::get('/probe/actor', fn () => DB::scalar('select current_actor()'))->middleware(['web', 'tenant', 'auth', 'signed-in']);
        $this->login()->assertNoContent();
        $this->app['auth']->forgetGuards();

        $this->getJson(self::A.'/probe/actor')->assertOk()->assertSee($this->user->id);
    }

    public function test_a_session_without_its_own_open_sign_in_is_ended(): void
    {
        // As those from before this version are.
        $this->actingAs($this->user)->getJson(self::A.'/me')->assertUnauthorized();
        $this->assertGuest();

        $foreign = $this->openSignIn($this->admin);
        $this->actingAs($this->user)->withSession([SignIns::SESSION_KEY => $foreign])->getJson(self::A.'/me')->assertUnauthorized();

        $this->signedInAs($this->user)->getJson(self::A.'/me')->assertOk();

        // Nothing else that the refused session held is kept.
        $this->actingAs($this->user)->withSession([SignIns::SESSION_KEY => $foreign, 'left' => 'over'])->getJson(self::A.'/me')->assertUnauthorized();
        $this->assertFalse(session()->has('left'));
    }

    public function test_every_route_that_needs_a_user_presents_the_sign_in(): void
    {
        $count = 0;
        foreach (app('router')->getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            if (in_array('auth', $middleware, true)) {
                $this->assertContains('signed-in', $middleware, $route->uri());
                $count++;
            }
        }
        $this->assertGreaterThan(50, $count);
    }

    /** The password was right, but it is no longer the user's when the sign-in is opened. */
    public function test_a_password_that_changes_while_signing_in_opens_nothing(): void
    {
        $user = (clone $this->user)->setRawAttributes([...$this->user->getAttributes(), 'password' => $this->passwordOf($this->user)]);
        $this->prepare($this->tenantA, fn () => $this->app->make(SignIns::class)->setPassword($this->user, 'a brand new password'));

        $this->assertNull($this->app->make(SignIns::class)->open($user));
        $this->assertSame([], $this->signIns());
    }

    public function test_signing_in_waits_for_a_change_of_the_same_user(): void
    {
        $hash = Hash::make('another password');
        foreach (["select set_password('%s', '{$hash}')" => 'password', "update users set is_active = false where id = '%s'" => 'is_active'] as $change => $name) {
            $user = $this->createUser($this->tenantA, "{$name}@a.test");
            $administrator = $this->connectAs($this->admin);
            $this->assertNotFalse(pg_query($administrator, sprintf($change, $user->id)));

            $config = DB::connection('pgsql_auth')->getConfig();
            $auth = pg_connect("host='{$config['host']}' port='{$config['port']}' dbname='{$config['database']}' user='{$config['username']}' password='{$config['password']}'", PGSQL_CONNECT_FORCE_NEW);
            // Closed after the test, also if it fails: an open transaction would block every later one.
            $this->connections[] = $auth;
            pg_query($auth, "begin; select set_config('app.current_tenant_id', '{$this->tenantA->id}', true)");
            pg_send_query($auth, "select open_sign_in('{$user->id}', '{$this->passwordOf($user)}', sha256('x'))");
            usleep(300_000);
            $this->assertTrue(pg_connection_busy($auth), $name);

            pg_query($administrator, 'commit');
            $this->assertSame('f', pg_fetch_result(pg_get_result($auth), 0, 0), $name);
        }
    }

    public function test_an_inactive_organization_has_nobody_signed_in(): void
    {
        $secret = $this->openSignIn($this->user);
        $this->owner()->table('tenants')->where('id', $this->tenantA->id)->update(['status' => 'suspended']);

        $this->assertNull($this->actor($secret));
        $this->assertNull($this->openSignIn($this->user));
    }

    public function test_the_migration_keeps_every_password_and_can_be_undone(): void
    {
        $migration = require database_path(self::MIGRATION);
        $other = $this->createUser($this->tenantB, 'other@b.test');
        $before = [$this->passwordOf($this->user), $this->passwordOf($other)];
        $this->owner()->table('tenants')->where('id', $this->tenantB->id)->update(['status' => 'suspended']);
        $access = [require database_path('migrations/2027_01_16_000001_record_access_changes.php'), require database_path('migrations/2027_01_16_000002_protect_access.php')];
        $later = require database_path('migrations/2027_01_14_000001_end_sign_ins_on_time.php');
        $timeout = fn () => DB::scalar("select current_setting('lock_timeout')");

        DB::usingConnection('pgsql_owner', function () use ($migration, $later, $access, $timeout) {
            DB::transaction(fn () => $access[1]->down());
            DB::transaction(fn () => $access[0]->down());
            DB::transaction(fn () => $later->down());
            // Neither direction makes everyone wait behind it.
            $this->assertSame('10s', DB::transaction(function () use ($migration, $timeout) {
                $migration->down();

                return $timeout();
            }));
            $this->assertSame(0, DB::table('pg_class')->whereIn('relname', ['user_passwords', 'user_sign_ins'])->count());
            // Old code goes on writing.
            DB::transaction(function () {
                DB::select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
                DB::table('users')->where('id', $this->user->id)->update(['name' => 'Changed by old code']);
            });
            $this->assertSame('10s', DB::transaction(function () use ($migration, $timeout) {
                $migration->up();

                return $timeout();
            }));
            DB::transaction(fn () => $later->up());
            DB::transaction(fn () => $access[0]->up());
            DB::transaction(fn () => $access[1]->up());
        });

        $kept = fn (User $user, Tenant $tenant) => $this->asOwner(fn (Connection $owner) => $owner->scalar('select password_hash from user_passwords where user_id = ?', [$user->id]), $tenant);
        $this->assertSame($before, [$kept($this->user, $this->tenantA), $kept($other, $this->tenantB)]);
        $this->assertSame($this->user->id, $this->actor($this->openSignIn($this->user)));
    }

    public function test_the_migrations_refuse_a_role_that_others_could_use_or_with_more_rights(): void
    {
        $normal = config('database.connections.pgsql_auth.username');
        $administrator = $this->owner()->scalar('select rolname from pg_roles where rolsuper order by oid limit 1');

        // pg_monitor comes with PostgreSQL and is a member of other roles, so it has their rights too.
        foreach (['no_such_role', $administrator, 'pg_monitor', DB::getConfig('username'), $this->owner()->getConfig('username'), config('database.connections.pgsql_scanner.username')] as $name) {
            $this->assertRoleIsRefused($name);
        }

        // The owner cannot create such roles, so it is shown a different list of them: first that a member of this one can sign in.
        $this->assertRoleIsRefused('pg_read_all_settings', "case when rolname = 'pg_monitor' then true else rolcanlogin end as rolcanlogin");

        foreach (['rolsuper', 'rolbypassrls', 'rolcreaterole', 'rolcreatedb', 'rolreplication'] as $right) {
            $this->assertRoleIsRefused($normal, "case when rolname = '{$normal}' then true else {$right} end as {$right}");
        }

        config(['database.connections.pgsql_auth.username' => $normal]);
        DB::usingConnection('pgsql_owner', fn () => (require database_path('migrations/2027_01_15_000001_check_who_signs_people_in.php'))->up());
    }

    /** By the migration that needs it, and by the one that checks databases of earlier versions. */
    private function assertRoleIsRefused(string $name, ?string $pretended = null): void
    {
        config(['database.connections.pgsql_auth.username' => $name]);

        foreach ([self::MIGRATION, 'migrations/2027_01_15_000001_check_who_signs_people_in.php'] as $file) {
            $this->owner()->beginTransaction();

            try {
                if ($pretended !== null) {
                    $columns = array_diff(['oid', 'rolname', 'rolsuper', 'rolbypassrls', 'rolcreaterole', 'rolcreatedb', 'rolreplication', 'rolcanlogin'], [Str::afterLast($pretended, ' ')]);
                    $this->owner()->statement('create temporary view pg_roles as select '.implode(', ', $columns).", {$pretended} from pg_catalog.pg_roles");
                    $this->owner()->statement('set local search_path = pg_temp, pg_catalog, public');
                }

                DB::usingConnection('pgsql_owner', fn () => (require database_path($file))->up());
                $this->fail("Accepted {$name} {$pretended}.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString("\"{$name}\", which signs people in", $e->getMessage());
            } finally {
                $this->owner()->rollBack();
            }
        }
    }

    /** Who PostgreSQL takes the runtime role to act for. */
    private function actor(?string $setting, ?Tenant $tenant = null): ?string
    {
        return $this->withDatabaseTenant($tenant ?? $this->tenantA, fn () => $this->currentActor($setting));
    }

    private function currentActor(?string $setting): ?string
    {
        if ($setting !== null) {
            DB::select("select set_config('app.sign_in', ?, true)", [$setting]);
        }

        return DB::scalar('select current_actor()');
    }

    /** @return list<object> */
    private function signIns(): array
    {
        return $this->asOwner(fn (Connection $owner) => $owner->select("select id, encode(secret_hash, 'hex') as hash, expires_at - created_at as lasts from user_sign_ins order by created_at"));
    }

    private function asOwner(Closure $callback, ?Tenant $tenant = null): mixed
    {
        return $this->owner()->transaction(function (Connection $owner) use ($callback, $tenant) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [($tenant ?? $this->tenantA)->id]);

            return $callback($owner);
        });
    }

    private function login(string $email = 'user@a.test', string $password = self::PASSWORD)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson(self::A.'/login', ['email' => $email, 'password' => $password]);
    }
}
