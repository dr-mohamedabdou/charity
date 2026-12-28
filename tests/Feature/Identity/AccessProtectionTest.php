<?php

namespace Tests\Feature\Identity;

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Identity\Services\RoleService;
use App\Domain\Identity\Services\SignIns;
use App\Domain\Identity\Services\UserService;
use App\Domain\Tenancy\Models\Tenant;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/** Who may change access, checked by PostgreSQL. All attempts are plain SQL as the runtime role, past the application. */
class AccessProtectionTest extends IdentityTestCase
{
    private const MANAGES = ['users.create', 'users.update', 'users.deactivate', 'roles.manage', 'roles.assign', 'branches.assign', 'approval_workflows.manage',
        'assistance_types.manage', 'families.update', 'beneficiaries.update', 'financial_accounts.manage'];

    /** May do everything here, but only in branch A1. */
    private User $manager;

    private User $worker;

    /** In A1 as well, with a permission that the manager does not have. */
    private User $accountant;

    /** @var array<string, string> IDs. */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = $this->createUser($this->tenantA, 'manager@a.test', self::MANAGES, ['A1']);
        $this->worker = $this->createUser($this->tenantA, 'worker@a.test', ['users.create'], ['A1']);
        $this->accountant = $this->createUser($this->tenantA, 'accountant@a.test', ['financial_transactions.post'], ['A1']);

        $this->ids = $this->prepare($this->tenantA, function () {
            $add = fn (string $table, array $row) => DB::table($table)->insertGetId(['tenant_id' => $this->tenantA->id, ...$row]);
            $type = $add('assistance_types', ['code' => 'food', 'name' => 'n']);
            $workflow = $add('approval_workflows', ['name' => 'n']);
            $version = $add('approval_workflow_versions', ['approval_workflow_id' => $workflow, 'version' => 1]);
            $account = fn (string $code, ?string $branch) => $add('financial_accounts', ['code' => $code, 'name' => 'n', 'type' => 'cashbox', 'currency' => 'EGP', 'branch_id' => $branch]);

            return [
                'type' => $type, 'workflow' => $workflow, 'version' => $version, 'empty' => $this->createRole('empty')->id, 'posts' => $this->createRole('posts', ['financial_transactions.post'])->id,
                'step' => $add('approval_workflow_steps', ['workflow_version_id' => $version, 'step_order' => 1, 'name' => 'n', 'role_id' => $this->createRole('approver')->id]),
                'family' => $add('families', ['family_code' => 'F1', 'name' => 'n', 'branch_id' => $this->branches['A1']]),
                'person' => $add('beneficiaries', ['beneficiary_code' => 'P1', 'full_name' => 'n', 'branch_id' => $this->branches['A1']]),
                'box' => $account('BOX', $this->branches['A1']), 'far' => $account('FAR', $this->branches['A2']), 'shared' => $account('ORG', null),
                'assignment' => $add('financial_account_assignments', ['financial_account_id' => $account('OLD', $this->branches['A1']), 'user_id' => $this->accountant->id, 'assigned_by_user_id' => $this->admin->id]),
            ];
        });
    }

    /** Gaps G11 and G12 of the design. Naming the administrator in a row or in the setting changes nothing. */
    public function test_without_a_sign_in_nothing_about_access_can_be_changed(): void
    {
        foreach ($this->changes($this->admin) as $name => $change) {
            foreach (['no sign-in' => null, 'the ID of the administrator' => $this->admin->id] as $setting => $value) {
                $this->assertRefused("{$name}, {$setting}", $change, $value, 'Nobody is signed in');
            }
        }
    }

    public function test_an_administrator_can_make_every_change(): void
    {
        foreach ($this->changes($this->admin) as $name => $change) {
            $this->assertGreaterThan(0, $this->attempt($change, $this->openSignIn($this->admin)), $name);
        }
    }

    /** Signed in, but without rights: someone in the same branch, and one who reaches every branch. */
    public function test_a_sign_in_alone_gives_no_right(): void
    {
        $wide = $this->createUser($this->tenantA, 'wide@a.test', ['users.view'], [], ['organization_wide_access' => true]);

        foreach ([$this->accountant, $wide] as $person) {
            foreach ($this->changes($person) as $name => $change) {
                $this->assertRefused($name, $change, $this->openSignIn($person), 'The person who is signed in may not');
            }
        }
    }

    /** One right is not another. */
    public function test_every_change_needs_its_own_permission(): void
    {
        $needed = [
            'new user' => 'users.create', 'first password' => 'users.create', 'first branch' => 'users.create', 'name' => 'users.update', 'address' => 'users.update', 'home branch' => 'users.update',
            'password' => 'users.update', 'deactivate' => 'users.deactivate', 'access to everything' => 'branches.assign', 'give a branch' => 'branches.assign', 'take a branch' => 'branches.assign',
            'give a role' => 'roles.assign', 'take a role' => 'roles.assign', 'new role' => 'roles.manage', 'change a role' => 'roles.manage', 'delete a role' => 'roles.manage',
            'add a permission' => 'roles.manage', 'remove a permission' => 'roles.manage', 'new workflow' => 'approval_workflows.manage', 'switch off a workflow' => 'approval_workflows.manage',
            'new version' => 'approval_workflows.manage', 'publish' => 'approval_workflows.manage', 'add a step' => 'approval_workflows.manage', 'remove a step' => 'approval_workflows.manage',
            'new type' => 'assistance_types.manage', 'eligibility of a type' => 'assistance_types.manage', 'move a family' => 'families.update', 'move a person' => 'beneficiaries.update',
            'assign to an account' => 'financial_accounts.manage', 'end an assignment' => 'financial_accounts.manage',
        ];
        $all = array_unique(array_values($needed));
        // What the roles and people changed below hold themselves.
        $held = ['financial_transactions.post'];
        $people = [];
        foreach ($all as $i => $permission) {
            $people[$permission] = [
                $this->createUser($this->tenantA, "only{$i}@a.test", [$permission, ...$held, ...($permission === 'users.create' ? [] : ['users.view'])], [], ['organization_wide_access' => true]),
                $this->createUser($this->tenantA, "but{$i}@a.test", [...array_diff($all, [$permission]), ...$held], [], ['organization_wide_access' => true]),
            ];
        }
        $this->assertSame(array_keys($this->changes($this->admin)), array_keys($needed));

        foreach ($needed as $name => $permission) {
            [$only, $allBut] = $people[$permission];
            $this->assertGreaterThan(0, $this->attempt($this->changes($only)[$name], $this->openSignIn($only)), $name);
            // Whoever may assign branches needs no other right to give the first one.
            if ($name !== 'first branch') {
                $this->assertRefused($name, $this->changes($allBut)[$name], $this->openSignIn($allBut), 'The person who is signed in may not');
            }
        }
    }

    public function test_nobody_gives_more_than_they_have(): void
    {
        $secret = $this->openSignIn($this->manager);
        $user = fn (User $user) => DB::table('users')->where('id', $user->id);
        $row = ['tenant_id' => $this->tenantA->id];
        $system = $this->withDatabaseTenant($this->tenantA, fn () => DB::table('roles')->where('is_system', true)->value('id'));
        $noBranch = $this->createUser($this->tenantA, 'none@a.test');
        $both = $this->createUser($this->tenantA, 'both@a.test', [], ['A1', 'A2']);
        $home = $this->createUser($this->tenantA, 'home@a.test', [], ['A1'], ['branch_id' => $this->branches['A2']]);
        $dormant = $this->createUser($this->tenantA, 'dormant@a.test', ['reports.view'], ['A1']);
        $this->prepare($this->tenantA, fn () => $dormant->roles()->update(['is_active' => false]));

        $refused = [
            'a role with more' => fn () => DB::table('user_roles')->insert([...$row, 'user_id' => $this->worker->id, 'role_id' => $this->ids['posts']]),
            'the administrator role' => fn () => DB::table('user_roles')->insert([...$row, 'user_id' => $this->worker->id, 'role_id' => $system]),
            'taking a role with more' => fn () => DB::table('user_roles')->where('user_id', $this->accountant->id)->delete(),
            'another branch' => fn () => DB::table('user_branch_access')->insert([...$row, 'user_id' => $this->worker->id, 'branch_id' => $this->branches['A2']]),
            'every branch' => fn () => $user($this->worker)->update(['organization_wide_access' => true]),
            'a home branch elsewhere' => fn () => $user($this->worker)->update(['branch_id' => $this->branches['A2']]),
            'a new user elsewhere' => fn () => DB::table('users')->insert([...$row, 'name' => 'x', 'email' => 'x@a.test', 'branch_id' => $this->branches['A2']]),
            'a role, from one branch' => fn () => DB::table('roles')->where('id', $this->ids['empty'])->update(['is_active' => false]),
            'a workflow, from one branch' => fn () => DB::table('approval_workflows')->update(['is_active' => false]),
            'a type, from one branch' => fn () => DB::table('assistance_types')->update(['requires_eligibility' => false]),
            'a family to elsewhere' => fn () => DB::table('families')->update(['branch_id' => $this->branches['A2']]),
            'a person to elsewhere' => fn () => DB::table('beneficiaries')->update(['branch_id' => $this->branches['A2']]),
            'an account elsewhere' => fn () => $this->assignDirectly('far', $this->worker, $this->manager),
            'an account of everyone' => fn () => $this->assignDirectly('shared', $this->worker, $this->manager),
            'in the name of someone else' => fn () => $this->assignDirectly('box', $this->worker, $this->admin),
            'ending in the name of someone else' => fn () => DB::table('financial_account_assignments')->where('id', $this->ids['assignment'])->update(['ended_at' => now(), 'ended_by_user_id' => $this->admin->id]),
        ];
        foreach (['the administrator' => $this->admin, 'someone with more rights' => $this->accountant, 'someone without a branch' => $noBranch, 'someone in two branches' => $both,
            'someone whose home is elsewhere' => $home, 'someone whose role is switched off' => $dormant] as $who => $other) {
            $refused["the password of {$who}"] = fn () => $this->setDirectly($other);
            $refused["the address of {$who}"] = fn () => $user($other)->update(['email' => 'taken@a.test']);
            $refused["a role for {$who}"] = fn () => DB::table('user_roles')->insert([...$row, 'user_id' => $other->id, 'role_id' => $this->ids['empty']]);
            $refused["a branch for {$who}"] = fn () => DB::table('user_branch_access')->insertOrIgnore([...$row, 'user_id' => $other->id, 'branch_id' => $this->branches['A1']]);
            $refused["deactivating {$who}"] = fn () => $user($other)->update(['is_active' => false]);
        }
        foreach ($refused as $name => $change) {
            $this->assertRefused($name, $change, $secret, 'The person who is signed in may not');
        }

        // Within their own branch it works.
        foreach ([fn () => $this->setDirectly($this->worker), fn () => $user($this->worker)->update(['name' => 'x']), fn () => $this->assignDirectly('box', $this->worker, $this->manager),
            fn () => DB::table('user_roles')->insert([...$row, 'user_id' => $this->worker->id, 'role_id' => $this->ids['empty']])] as $change) {
            $this->assertGreaterThan(0, $this->attempt($change, $secret));
        }

        // Someone who reaches every branch, but lacks the permission that would be given or taken.
        $wide = $this->createUser($this->tenantA, 'wide@a.test', self::MANAGES, [], ['organization_wide_access' => true]);
        $more = $this->permission('financial_transactions.post');
        foreach ([
            fn () => DB::table('role_permissions')->insert([...$row, 'role_id' => $this->ids['empty'], 'permission_id' => $more]),
            fn () => DB::table('role_permissions')->where('role_id', $this->ids['posts'])->delete(),
            fn () => DB::table('role_permissions')->insert([...$row, 'role_id' => $this->ids['posts'], 'permission_id' => $this->permission('users.create')]),
            fn () => DB::table('roles')->where('id', $this->ids['posts'])->update(['is_active' => false]),
            fn () => DB::table('roles')->where('id', $this->ids['posts'])->delete(),
        ] as $i => $change) {
            $this->assertRefused("role {$i}", $change, $this->openSignIn($wide), 'The person who is signed in may not');
        }
        // Published in the name of someone else.
        $this->assertRefused('publishing', fn () => DB::table('approval_workflow_versions')->update(['published_at' => now(), 'published_by_user_id' => $this->admin->id]),
            $this->openSignIn($wide), 'Only the person who is signed in can be named');
        // Nor may anyone who does not reach every branch give access to all of them.
        $this->assertRefused('access to everything, taken', fn () => $user($wide)->update(['organization_wide_access' => false]), $secret, 'may not change this user');
    }

    public function test_nobody_changes_their_own_access(): void
    {
        foreach ([$this->manager, $this->admin] as $person) {
            $own = fn () => DB::table('users')->where('id', $person->id);
            $row = ['tenant_id' => $this->tenantA->id, 'user_id' => $person->id];
            foreach ([
                'a role' => fn () => DB::table('user_roles')->insert([...$row, 'role_id' => $this->ids['empty']]),
                'their role' => fn () => DB::table('user_roles')->where('user_id', $person->id)->delete(),
                'a branch' => fn () => DB::table('user_branch_access')->insertOrIgnore([...$row, 'branch_id' => $this->branches['A1']]),
                'active' => fn () => $own()->update(['is_active' => false]),
                'every branch' => fn () => $own()->update(['organization_wide_access' => ! $person->organization_wide_access]),
            ] as $name => $change) {
                $this->assertRefused($name, $change, $this->openSignIn($person), 'The person who is signed in may not');
            }

            // Their password and name are theirs, as in the application, if they may change users at all.
            $this->assertSame(1, $this->attempt(fn () => $own()->update(['name' => 'x']), $this->openSignIn($person)));
            $this->assertSame(1, $this->attempt(fn () => $this->setDirectly($person), $this->openSignIn($person)));
        }
        $this->assertRefused('password', fn () => $this->setDirectly($this->accountant), $this->openSignIn($this->accountant), 'may not set the password');
    }

    /** Someone may create people, but place them only where they are themselves. */
    public function test_a_new_user_is_placed_before_the_password_completes_them(): void
    {
        $row = ['tenant_id' => $this->tenantA->id];
        $create = function (array $branches, array $attributes = [], bool $isComplete = true) use ($row) {
            $user = (new User)->forceFill(['id' => (string) Str::uuid7()]);
            DB::table('users')->insert([...$row, 'id' => $user->id, 'name' => 'x', 'email' => 'x@a.test', ...$attributes]);
            foreach ($branches as $code) {
                DB::table('user_branch_access')->insert([...$row, 'user_id' => $user->id, 'branch_id' => $this->branches[$code]]);
            }

            return $isComplete ? $this->setDirectly($user) : $user;
        };
        $secret = $this->openSignIn($this->worker);

        $this->assertSame(1, $this->attempt(fn () => $create(['A1']), $secret));
        $this->assertRefused('taking one away', function () use ($create) {
            DB::table('user_branch_access')->where('user_id', $create(['A1'], isComplete: false)->id)->delete();
        }, $secret, 'may not give or take away this branch');
        $this->assertRefused('without a branch', fn () => $create([]), $secret, 'may not set the password');
        $this->assertRefused('elsewhere', fn () => $create(['A2']), $secret, 'may not give or take away this branch');
        $this->assertRefused('everywhere', fn () => $create(['A1'], ['organization_wide_access' => true]), $secret, 'may not change this user');
        $this->assertRefused('with a role', function () use ($create, $row) {
            $user = $create(['A1'], isComplete: false);
            DB::table('user_roles')->insert([...$row, 'user_id' => $user->id, 'role_id' => $this->ids['empty']]);
        }, $secret, 'may not give or take away this role');

        // That right ends with the first password.
        $this->assertRefused('a complete one', fn () => DB::table('user_branch_access')->insert([...$row, 'user_id' => $this->createUser($this->tenantA, 'done@a.test')->id, 'branch_id' => $this->branches['A1']]),
            $secret, 'may not give or take away this branch');
        $this->assertRefused('another password', fn () => [$create(['A1']), DB::table('users')->where('email', 'x@a.test')->get()->each(fn ($user) => $this->setDirectly((new User)->forceFill(['id' => $user->id])))],
            $secret, 'may not set the password');
        // Whoever has no password yet cannot sign in.
        $this->prepare($this->tenantA, fn () => DB::table('users')->insert([...$row, 'name' => 'x', 'email' => 'unfinished@a.test']));
        $this->assertNull($this->app->make(SignIns::class)->findPassword($this->tenantA->id, 'unfinished@a.test'));
    }

    public function test_passwords_cannot_be_read_or_written_but_through_the_function(): void
    {
        $this->assertSame(0, DB::table('information_schema.columns')->where(['table_name' => 'users', 'column_name' => 'password'])->count());
        $granted = $this->owner()->select("select table_name || ' ' || string_agg(privilege_type, ' ' order by privilege_type) as granted from information_schema.role_table_grants
            where grantee = ? and table_name in ('access_changes', 'permissions', 'role_permissions', 'roles', 'user_branch_access', 'user_passwords', 'user_roles', 'users') group by table_name order by 1", [DB::getConfig('username')]);
        $this->assertSame(['permissions SELECT', 'role_permissions DELETE INSERT SELECT', 'roles DELETE SELECT', 'user_branch_access DELETE INSERT SELECT', 'user_roles DELETE INSERT SELECT', 'users SELECT'],
            array_column($granted, 'granted'));
        foreach (['select password_hash from user_passwords', 'delete from user_passwords', "update user_passwords set password_hash = 'x'"] as $sql) {
            $this->assertRefused($sql, fn () => DB::select($sql), $this->openSignIn($this->admin), 'permission denied');
        }

        $set = fn (?string $hash, ?string $person = null) => fn () => DB::select('select set_password(?, ?)', [$person ?? $this->worker->id, $hash]);
        foreach ([null, '', self::PASSWORD, 'x$2y$12$'] as $hash) {
            $this->assertSqlState('23514', fn () => $this->attempt($set($hash), $this->openSignIn($this->admin)));
        }
        $other = $this->createUser($this->tenantB, 'other@b.test');
        foreach ([$other->id, (string) Str::uuid()] as $person) {
            $this->assertRefused('of nobody here', $set(Hash::make('x'), $person), $this->openSignIn($this->admin), 'may not set the password');
        }
        foreach (['pgsql_auth', 'pgsql_scanner'] as $connection) {
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => DB::connection($connection)->select('select set_password(?, ?)', [$this->worker->id, Hash::make('x')]));
        }
        $this->assertTrue(Hash::check(self::PASSWORD, $this->passwordOf($this->worker)));

        $this->attempt(fn () => $this->app->make(SignIns::class)->setPassword($this->worker, 'a brand new password'), $this->openSignIn($this->admin), isKept: true);
        $this->assertTrue(Hash::check('a brand new password', $this->passwordOf($this->worker)));
    }

    public function test_the_tricks_of_the_design_do_not_help(): void
    {
        $promote = fn () => (int) DB::table('user_branch_access')->insert(['tenant_id' => $this->tenantA->id, 'user_id' => $this->worker->id, 'branch_id' => $this->branches['A2']]);
        $secret = $this->openSignIn($this->admin);
        $this->assertSame(1, $this->attempt($promote, $secret));

        // A level that could hide a sign-out.
        foreach (['repeatable read', 'serializable'] as $level) {
            DB::beginTransaction();
            try {
                DB::statement("set transaction isolation level {$level}");
                DB::select("select set_config('app.current_tenant_id', ?, true), set_config('app.sign_in', ?, true)", [$this->tenantA->id, $secret]);
                $this->assertSame($this->admin->id, DB::scalar('select current_actor()'));
                $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, $promote);
            } finally {
                DB::rollBack();
            }
        }

        // Another organization, set before or by the same statement.
        $adminB = $this->createAdministrator($this->tenantB, 'admin@b.test');
        $this->assertRefused('a sign-in of another organization', $promote, $this->openSignIn($adminB), 'Nobody is signed in');
        $switching = fn () => DB::insert(
            "with other as materialized (select set_config('app.current_tenant_id', ?, true)) insert into user_branch_access (tenant_id, user_id, branch_id) select ?, ?, ? from other",
            [$this->tenantB->id, $this->tenantA->id, $this->worker->id, $this->branches['A2']],
        );
        // Neither with a sign-in of this one, nor of the other, where the administrator is somebody.
        foreach ([$secret, $this->openSignIn($adminB)] as $presented) {
            $this->assertRefused('another organization in the statement', $switching, $presented, 'Nobody is signed in');
        }

        // Rights lost within the same transaction, or a moment ago.
        $helper = $this->createUser($this->tenantA, 'helper@a.test', ['roles.manage', 'branches.assign'], [], ['organization_wide_access' => true]);
        $this->assertRefused('after giving up the right', function () use ($helper, $promote) {
            DB::table('roles')->whereIn('id', DB::table('user_roles')->where('user_id', $helper->id)->select('role_id'))->update(['is_active' => false]);
            $promote();
        }, $this->openSignIn($helper), 'may not give or take away this branch');
        $this->assertRefused('after signing out', fn () => [DB::select('select end_sign_in()'), $promote()], $this->openSignIn($this->admin), 'Nobody is signed in');

        // Postponing, and columns that nobody changes.
        $this->assertRefused('postponed', fn () => [DB::statement('set constraints all deferred'), $promote()], null, 'Nobody is signed in');
        foreach (['users' => ['tenant_id' => $this->tenantB->id], 'roles' => ['code' => 'x']] as $table => $values) {
            $this->assertRefused($table, fn () => DB::table($table)->update($values), $secret, 'permission denied');
        }
        $this->assertRefused('last sign-in', fn () => DB::table('users')->update(['last_login_at' => null]), $secret, 'permission denied');
        $this->assertRefused('switching the rules off', fn () => DB::statement('alter table users disable trigger users_check_access'), $secret, 'must be owner');
    }

    /** The same rules exist twice, so their answers are compared for many people. */
    public function test_the_application_and_postgresql_agree(): void
    {
        $permissions = ['users.view', 'users.update', 'roles.assign'];
        $people = [$this->admin, $this->manager, $this->worker, $this->accountant];
        foreach ([[], ['A1'], ['A2'], ['A1', 'A2']] as $i => $branches) {
            foreach ([[], array_slice($permissions, 0, 1), $permissions] as $j => $held) {
                foreach ([[], ['branch_id' => $this->branches['A2']], ['organization_wide_access' => true], ['is_active' => false]] as $k => $attributes) {
                    $people[] = $this->createUser($this->tenantA, "p{$i}{$j}{$k}@a.test", $held, $branches, $attributes);
                }
            }
        }
        // A role that is switched off counts for the one who is changed, not for the one who changes.
        $this->prepare($this->tenantA, fn () => $people[count($people) - 4]->roles()->update(['is_active' => false]));

        $this->asTenant($this->tenantA, function () use ($people, $permissions) {
            $access = $this->app->make(AccessControl::class);
            $roles = Role::with('permissions')->get();
            $answers = ['covers' => [], 'holds' => [], 'role' => [], 'branch' => []];
            foreach ($people as $person) {
                foreach ($people as $other) {
                    $answers['covers'][] = $expected = $access->covers($person, $other);
                    $this->assertSame($expected, DB::scalar('select covers_person(?, ?, ?)', [$this->tenantA->id, $person->id, $other->id]), "{$person->email} covers {$other->email}");
                }
                foreach ($permissions as $code) {
                    $answers['holds'][] = $expected = $access->hasPermission($person, $code);
                    $this->assertSame($expected, DB::scalar('select holds_permission(?, ?, ?)', [$this->tenantA->id, $person->id, $code]), "{$person->email} holds {$code}");
                }
                foreach ($roles as $role) {
                    $answers['role'][] = $expected = $access->holdsAll($person, $role->permissions->pluck('code')->all());
                    $this->assertSame($expected, DB::scalar('select holds_all_of_role(?, ?, ?)', [$this->tenantA->id, $person->id, $role->id]), "{$person->email} holds all of {$role->code}");
                }
                foreach ($this->branches as $code => $branch) {
                    $answers['branch'][] = $expected = $access->hasBranchAccess($person, $branch);
                    $this->assertSame($expected, DB::scalar('select reaches_branch(?, ?, ?)', [$this->tenantA->id, $person->id, $branch]), "{$person->email} reaches {$code}");
                }
            }
            // Both answers occur, or nothing was compared.
            foreach ($answers as $question => $given) {
                $this->assertContains(true, $given, $question);
                $this->assertContains(false, $given, $question);
            }
        });
    }

    /** The order of the changes matters, because PostgreSQL checks each of them. */
    public function test_someone_can_take_the_right_to_manage_roles_from_their_own_role(): void
    {
        $person = $this->createUser($this->tenantA, 'own@a.test', ['roles.manage', 'roles.view', 'users.view'], [], ['organization_wide_access' => true]);
        $this->asTenant($this->tenantA, function () use ($person) {
            $role = $person->roles()->first();
            $service = $this->app->make(RoleService::class);
            $service->syncPermissions($person, $role, ['users.view']);
            $this->assertSame(['users.view'], $this->app->make(AccessControl::class)->permissionCodes($person));
        });
    }

    public function test_every_change_is_recorded_for_good(): void
    {
        $secret = $this->openSignIn($this->admin);
        // What the test itself prepares is the owner's work.
        $recorded = fn () => $this->recorded()->whereNotNull('actor_user_id')->values();
        $this->assertCount(0, $recorded());
        $changes = $this->changes($this->admin);
        // Last, because others need it.
        $changes += ['delete it' => $changes['delete a role']];
        unset($changes['delete a role']);
        foreach ($changes as $name => $change) {
            $before = $recorded()->count();
            $this->attempt($change, $secret);
            $this->assertCount($before, $recorded(), 'What is undone is not recorded.');
            $this->attempt($change, $secret, isKept: true);
            $this->assertGreaterThan($before, $recorded()->count(), $name);
        }
        $rows = $recorded();
        $this->assertSame([$this->admin->id], $rows->pluck('actor_user_id')->unique()->values()->all());
        $this->assertSame([DB::getConfig('username')], $rows->pluck('database_role')->unique()->values()->all());

        // Values only of what identifies nobody.
        $given = $rows->firstWhere('changed_table', 'user_roles');
        $this->assertSame(['role_id', 'user_id'], collect(json_decode($given->after, true))->keys()->sort()->values()->all());
        $all = json_encode($rows);
        foreach (['new-name', 'new@a.test', 'changed@a.test', '$2y$', self::PASSWORD, $secret, hash('sha256', $secret)] as $private) {
            $this->assertStringNotContainsString($private, $all);
        }
        $this->assertStringContainsString('{email}', $all);
        $this->assertStringContainsString('password_hash', $all);

        // Nothing is recorded where nothing changed, nor when someone signs in.
        $count = $this->recorded()->count();
        $this->attempt(fn () => DB::table('users')->where('id', $this->worker->id)->update(['is_active' => DB::raw('is_active'), 'updated_at' => now()]), $secret, isKept: true);
        $this->openSignIn($this->worker) ?? $this->openSignIn($this->manager);
        $this->assertCount($count, $this->recorded());

        // The owner's role is not bound by the rules, but recorded as well.
        $this->createUser($this->tenantA, 'by-owner@a.test');
        $last = $this->recorded()->last();
        $this->assertSame([null, $this->owner()->getConfig('username'), 'user_passwords'], [$last->actor_user_id, $last->database_role, $last->changed_table]);

        foreach (['select 1 from access_changes', 'delete from access_changes', 'update access_changes set actor_user_id = null', "insert into access_changes (tenant_id, database_role, changed_table, change) values ('{$this->tenantA->id}', 'x', 'x', 'INSERT')"] as $sql) {
            $this->assertRefused($sql, fn () => DB::select($sql), $secret, 'permission denied');
        }
    }

    public function test_a_refused_change_through_the_application_changes_nothing(): void
    {
        // The application thinks it is the administrator, but nobody signed in as they.
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertNull(DB::scalar('select current_actor()')));
        $before = $this->passwordOf($this->worker);
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->asTenant($this->tenantA, function () {
            $user = User::findOrFail($this->worker->id);
            $user->forceFill(['name' => 'Changed'])->save();
        }));
        $this->assertSame($before, $this->passwordOf($this->worker));
        $this->asTenant($this->tenantA, fn () => $this->assertSame('worker@a.test', User::findOrFail($this->worker->id)->name));

        // A person in the application keeps working as before.
        $this->asTenant($this->tenantA, fn () => $this->app->make(UserService::class)->update($this->admin, $this->worker, ['name' => 'Changed', 'password' => 'a brand new password']));
        $this->assertTrue(Hash::check('a brand new password', $this->passwordOf($this->worker)));
    }

    public function test_moves_need_the_permission_in_both_branches(): void
    {
        foreach (['families' => 'families.update', 'beneficiaries' => 'beneficiaries.update'] as $table => $permission) {
            $move = fn () => DB::table($table)->update(['branch_id' => $this->branches['A2']]);
            foreach ([[['A1'], false], [['A2'], false], [['A1', 'A2'], true]] as $i => [$branches, $isAllowed]) {
                $person = $this->createUser($this->tenantA, "{$table}{$i}@a.test", [$permission], $branches);
                $isAllowed ? $this->assertSame(1, $this->attempt($move, $this->openSignIn($person)))
                    : $this->assertRefused("{$table} {$i}", $move, $this->openSignIn($person), 'may not move');
            }
            // Other details are not access.
            $this->assertSame(1, $this->attempt(fn () => DB::table($table)->update(['notes' => 'x']), null));
        }
    }

    public function test_the_migration_can_be_undone_and_keeps_passwords_and_records(): void
    {
        $migrations = [require database_path('migrations/2027_01_16_000001_record_access_changes.php'), require database_path('migrations/2027_01_16_000002_protect_access.php')];
        $run = fn (Closure $step) => DB::usingConnection('pgsql_owner', fn () => DB::transaction(function () use ($step) {
            $step();

            return DB::scalar("select current_setting('lock_timeout')");
        }));
        $other = $this->createUser($this->tenantB, 'other@b.test');
        $this->prepare($this->tenantA, fn () => DB::table('users')->insert(['tenant_id' => $this->tenantA->id, 'name' => 'x', 'email' => 'unfinished@a.test']));
        $passwords = fn () => [$this->passwordOf($this->worker), $this->passwordOf($other)];
        $before = $passwords();
        $shape = fn () => json_encode([
            $this->owner()->select("select attrelid::regclass::text as name, attname, attacl::text from pg_attribute where attrelid in ('users'::regclass, 'roles'::regclass) and attnum > 0 and not attisdropped order by 1, 2"),
            $this->owner()->select("select relname, relacl::text from pg_class where relnamespace = 'public'::regnamespace order by 1"),
            $this->owner()->select("select proname, prosrc, prosecdef, proacl::text from pg_proc where pronamespace = 'public'::regnamespace order by 1, oidvectortypes(proargtypes)"),
            $this->owner()->select('select tgrelid::regclass::text as name, tgname, pg_get_triggerdef(oid) from pg_trigger where not tgisinternal order by 1, 2'),
        ]);
        $complete = $shape();
        $records = $this->recorded()->count();

        try {
            $this->assertSame('10s', $run(fn () => $migrations[1]->down()));
            // The version before it signs people in and changes them, without anyone checking.
            $this->withDatabaseTenant($this->tenantA, function () {
                $this->assertSame(1, DB::table('users')->where('id', $this->worker->id)->update(['password' => Hash::make('set by old code')]));
                $this->assertSame('!', DB::table('users')->where('email', 'unfinished@a.test')->value('password'));
            });
            $this->assertTrue(Hash::check('set by old code', $this->passwordOf($this->worker)));
            $this->assertNotNull($this->openSignIn($this->worker));
            $this->assertCount($records + 2, $this->recorded(), 'The change, and what the one without a password was given.');

            $this->assertSame('10s', $run(fn () => $migrations[0]->down()));
            $this->assertCount($records + 2, $this->recorded());
            $this->assertSame('10s', $run(fn () => $migrations[0]->up()));

            // Never drop a password that is kept nowhere else.
            $keep = fn (string $hash) => $this->prepare($this->tenantB, fn () => DB::table('user_passwords')->where('user_id', $other->id)->update(['password_hash' => $hash]));
            $keep('x');
            try {
                $run(fn () => $migrations[1]->up());
                $this->fail('A password was lost.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Nothing was changed', $e->getMessage());
            }
            $keep($before[1]);
        } finally {
            $this->artisan('migrate', ['--database' => 'pgsql_owner', '--force' => true]);
            if (DB::table('information_schema.columns')->where(['table_name' => 'users', 'column_name' => 'password'])->exists()) {
                $run(fn () => $migrations[1]->up());
            }
        }

        $this->assertSame($before[1], $passwords()[1]);
        $this->assertSame($complete, $shape());
    }

    /**
     * One example of every change of access, by name. Each really changes something.
     *
     * @return array<string, Closure>
     */
    private function changes(User $actor): array
    {
        $row = ['tenant_id' => $this->tenantA->id];
        $user = fn () => DB::table('users')->where('id', $this->accountant->id);
        $unfinished = function (string $email) use ($row) {
            $id = (string) Str::uuid7();
            $this->prepare($this->tenantA, fn () => DB::table('users')->insert([...$row, 'id' => $id, 'name' => 'x', 'email' => $email.Str::lower(Str::random(8)).'@a.test']));

            return $id;
        };
        $unfinishedIds = [$unfinished('a'), $unfinished('b')];

        return [
            'new user' => fn () => (int) DB::table('users')->insert([...$row, 'name' => 'new-name', 'email' => 'new@a.test']),
            'first password' => fn () => $this->setDirectly((new User)->forceFill(['id' => $unfinishedIds[0]])),
            'first branch' => fn () => (int) DB::table('user_branch_access')->insert([...$row, 'user_id' => $unfinishedIds[1], 'branch_id' => $this->branches['A1']]),
            'name' => fn () => $user()->update(['name' => 'new-name']),
            'address' => fn () => $user()->update(['email' => 'changed@a.test']),
            'home branch' => fn () => $user()->update(['branch_id' => $this->branches['A2']]),
            'password' => fn () => $this->setDirectly($this->accountant),
            'deactivate' => fn () => $user()->update(['is_active' => false]),
            'access to everything' => fn () => $user()->update(['organization_wide_access' => true]),
            'give a branch' => fn () => (int) DB::table('user_branch_access')->insert([...$row, 'user_id' => $this->accountant->id, 'branch_id' => $this->branches['A2']]),
            'take a branch' => fn () => DB::table('user_branch_access')->where('user_id', $this->accountant->id)->delete(),
            'give a role' => fn () => (int) DB::table('user_roles')->insert([...$row, 'user_id' => $this->accountant->id, 'role_id' => $this->ids['empty']]),
            'take a role' => fn () => DB::table('user_roles')->where('user_id', $this->accountant->id)->delete(),
            'new role' => fn () => (int) DB::table('roles')->insert([...$row, 'name' => 'new-name', 'code' => 'new']),
            'change a role' => fn () => DB::table('roles')->where('id', $this->ids['posts'])->update(['is_active' => false]),
            'delete a role' => fn () => DB::table('roles')->where('id', $this->ids['posts'])->delete(),
            'add a permission' => fn () => (int) DB::table('role_permissions')->insert([...$row, 'role_id' => $this->ids['empty'], 'permission_id' => $this->permission('financial_transactions.post')]),
            'remove a permission' => fn () => DB::table('role_permissions')->where('role_id', $this->ids['posts'])->delete(),
            'new workflow' => fn () => (int) DB::table('approval_workflows')->insert([...$row, 'name' => 'n', 'assistance_type_id' => $this->ids['type']]),
            'switch off a workflow' => fn () => DB::table('approval_workflows')->where('id', $this->ids['workflow'])->update(['is_active' => false]),
            'new version' => function () use ($row, $actor) {
                $this->prepare($this->tenantA, fn () => DB::table('approval_workflow_versions')->whereNull('published_at')->update(['published_at' => now(), 'published_by_user_id' => $actor->id]));

                return (int) DB::table('approval_workflow_versions')->insert([...$row, 'approval_workflow_id' => $this->ids['workflow'], 'version' => random_int(2, 1_000_000)]);
            },
            'publish' => function () use ($actor) {
                $draft = $this->prepare($this->tenantA, fn () => DB::table('approval_workflow_versions')->whereNull('published_at')->value('id')
                    ?? DB::table('approval_workflow_versions')->insertGetId(['tenant_id' => $this->tenantA->id, 'approval_workflow_id' => $this->ids['workflow'], 'version' => random_int(2, 1_000_000)]));

                return DB::table('approval_workflow_versions')->where('id', $draft)->update(['published_at' => now(), 'published_by_user_id' => $actor->id]);
            },
            'add a step' => fn () => (int) DB::table('approval_workflow_steps')->insert([...$row, 'workflow_version_id' => $this->draftVersion(), 'step_order' => 2, 'name' => 'n', 'role_id' => $this->ids['empty']]),
            'remove a step' => fn () => DB::table('approval_workflow_steps')->where('workflow_version_id', $this->draftVersion(withStep: true))->delete(),
            'new type' => fn () => (int) DB::table('assistance_types')->insert([...$row, 'code' => 'new', 'name' => 'n']),
            'eligibility of a type' => fn () => DB::table('assistance_types')->where('id', $this->ids['type'])->update(['requires_eligibility' => DB::raw('not requires_eligibility')]),
            'move a family' => fn () => DB::table('families')->where('id', $this->ids['family'])->update(['branch_id' => $this->branches['A2']]),
            'move a person' => fn () => DB::table('beneficiaries')->where('id', $this->ids['person'])->update(['branch_id' => $this->branches['A2']]),
            'assign to an account' => fn () => $this->assignDirectly('box', $this->accountant, $actor),
            'end an assignment' => fn () => DB::table('financial_account_assignments')->where('id', $this->ids['assignment'])->update(['ended_at' => now(), 'ended_by_user_id' => $actor->id]),
        ];
    }

    private function draftVersion(bool $withStep = false): string
    {
        return $this->prepare($this->tenantA, function () use ($withStep) {
            $id = DB::table('approval_workflow_versions')->whereNull('published_at')->value('id')
                ?? DB::table('approval_workflow_versions')->insertGetId(['tenant_id' => $this->tenantA->id, 'approval_workflow_id' => $this->ids['workflow'], 'version' => random_int(2, 1_000_000)]);
            if ($withStep && DB::table('approval_workflow_steps')->where('workflow_version_id', $id)->doesntExist()) {
                DB::table('approval_workflow_steps')->insert(['tenant_id' => $this->tenantA->id, 'workflow_version_id' => $id, 'step_order' => 1, 'name' => 'n', 'role_id' => $this->ids['empty']]);
            }

            return $id;
        });
    }

    private function assignDirectly(string $account, User $user, User $by): int
    {
        return (int) DB::table('financial_account_assignments')->insert([
            'tenant_id' => $this->tenantA->id, 'financial_account_id' => $this->ids[$account], 'user_id' => $user->id, 'assigned_by_user_id' => $by->id,
        ]);
    }

    private function setDirectly(User $user): int
    {
        return count(DB::select('select set_password(?, ?)', [$user->id, Hash::make('x')]));
    }

    private function permission(string $code): string
    {
        return Permission::on('pgsql_owner')->firstWhere('code', $code)->id;
    }

    /** As the runtime role in tenant A, with this secret, and undone unless it is to be kept. */
    private function attempt(Closure $change, ?string $secret, bool $isKept = false): mixed
    {
        DB::beginTransaction();

        try {
            DB::select("select set_config('app.current_tenant_id', ?, true), set_config('app.sign_in', ?, true)", [$this->tenantA->id, $secret ?? '']);
            $result = $change();
            $isKept ? DB::commit() : DB::rollBack();

            return $result;
        } finally {
            DB::rollBack(0);
        }
    }

    private function assertRefused(string $name, Closure $change, ?string $secret, string $message): void
    {
        try {
            $this->attempt($change, $secret);
        } catch (\PDOException $e) {
            $this->assertSame(self::INSUFFICIENT_PRIVILEGE, (string) $e->getCode(), "{$name}: {$e->getMessage()}");
            $this->assertStringContainsString($message, $e->getMessage(), $name);

            return;
        }

        $this->fail("Not refused: {$name}.");
    }

    private function recorded(?Tenant $tenant = null): Collection
    {
        return $this->prepare($tenant ?? $this->tenantA, fn () => DB::table('access_changes')->orderBy('id')->get());
    }
}
