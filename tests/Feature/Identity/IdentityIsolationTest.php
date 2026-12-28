<?php

namespace Tests\Feature\Identity;

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Exceptions\TenantContextViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;

/** Constraints and row-level security of the IAM tables, tested as the runtime role. */
class IdentityIsolationTest extends IdentityTestCase
{
    private const TENANT_TABLES = ['users', 'roles', 'role_permissions', 'user_roles', 'user_branch_access'];

    private User $userA;

    private User $userB;

    private string $roleA;

    private string $roleB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userA = $this->createUser($this->tenantA, 'user@a.test', ['users.view'], ['A1']);
        $this->userB = $this->createUser($this->tenantB, 'user@b.test', ['users.view'], ['B1']);
        $this->roleA = $this->asTenant($this->tenantA, fn () => $this->userA->roles()->first()->id);
        $this->roleB = $this->asTenant($this->tenantB, fn () => $this->userB->roles()->first()->id);
    }

    public function test_iam_rows_are_visible_only_to_their_tenant(): void
    {
        foreach ([$this->tenantA, $this->tenantB] as $tenant) {
            $this->withDatabaseTenant($tenant, function () use ($tenant) {
                foreach (self::TENANT_TABLES as $table) {
                    $this->assertSame([$tenant->id], DB::table($table)->distinct()->pluck('tenant_id')->all(), $table);
                }
            });
        }
    }

    public function test_iam_rows_are_closed_without_a_tenant(): void
    {
        foreach (self::TENANT_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }

        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => DB::table('users')->insert($this->userRow($this->tenantA->id)));
        $this->assertSame(0, User::count());

        $this->expectException(TenantContextViolation::class);
        (new User(['name' => 'X', 'email' => 'x@a.test']))->save();
    }

    public function test_rows_cannot_be_written_for_another_tenant(): void
    {
        $permission = Permission::first()->id;
        $rows = [
            'users' => $this->userRow($this->tenantB->id),
            'roles' => ['tenant_id' => $this->tenantB->id, 'name' => 'X', 'code' => 'x'],
            'role_permissions' => ['tenant_id' => $this->tenantB->id, 'role_id' => $this->roleB, 'permission_id' => $permission],
            'user_roles' => ['tenant_id' => $this->tenantB->id, 'user_id' => $this->userB->id, 'role_id' => $this->roleB],
            'user_branch_access' => ['tenant_id' => $this->tenantB->id, 'user_id' => $this->userB->id, 'branch_id' => $this->branches['B1']],
        ];

        foreach ($rows as $table => $row) {
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant(
                $this->tenantA, fn () => DB::table($table)->insert($row),
            ));
        }
    }

    public function test_another_tenants_rows_cannot_be_changed_or_deleted(): void
    {
        $this->withDatabaseTenant($this->tenantA, function () {
            $this->assertSame(0, DB::table('users')->where('id', $this->userB->id)->update(['name' => 'Changed']));
            $this->assertSame(0, DB::table('roles')->where('id', $this->roleB)->update(['name' => 'Changed']));

            foreach (['roles' => 'id', 'role_permissions' => 'role_id', 'user_roles' => 'role_id'] as $table => $column) {
                $this->assertSame(0, DB::table($table)->where($column, $this->roleB)->delete(), $table);
            }

            $this->assertSame(0, DB::table('user_branch_access')->where('user_id', $this->userB->id)->delete());
        });

        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant(
            $this->tenantA, fn () => DB::table('users')->where('id', $this->userA->id)->update(['tenant_id' => $this->tenantB->id]),
        ));
    }

    /** The tenant_id is allowed here, so for the owner only the composite foreign keys can refuse. */
    #[DataProvider('crossTenantReferences')]
    public function test_references_to_another_tenants_records_are_rejected(string $table, array $references): void
    {
        $ids = [
            'userA' => $this->userA->id, 'userB' => $this->userB->id,
            'roleA' => $this->roleA, 'roleB' => $this->roleB,
            'branchA' => $this->branches['A2'], 'branchB' => $this->branches['B1'],
        ];
        $row = ['tenant_id' => $this->tenantA->id, ...array_map(fn (string $key) => $ids[$key], $references)];

        if ($table === 'users') {
            $row = [...$this->userRow($this->tenantA->id), ...$row];
        }

        // As the owner, whom the rules for access do not bind, to reach the foreign key.
        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, fn () => $this->prepare($this->tenantA, fn () => DB::table($table)->insert($row)));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table($table)->insert($row)));
    }

    public static function crossTenantReferences(): array
    {
        return [
            'primary branch' => ['users', ['branch_id' => 'branchB']],
            'role of another tenant' => ['user_roles', ['user_id' => 'userA', 'role_id' => 'roleB']],
            'user of another tenant' => ['user_roles', ['user_id' => 'userB', 'role_id' => 'roleA']],
            'branch of another tenant' => ['user_branch_access', ['user_id' => 'userA', 'branch_id' => 'branchB']],
            'branch for another tenants user' => ['user_branch_access', ['user_id' => 'userB', 'branch_id' => 'branchA']],
        ];
    }

    public function test_permissions_cannot_be_added_to_another_tenants_role(): void
    {
        // As the owner, whom the system-role policy does not cover, to reach the foreign key.
        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, fn () => $this->owner()->transaction(function () {
            $this->owner()->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $this->owner()->table('role_permissions')->insert([
                'tenant_id' => $this->tenantA->id, 'role_id' => $this->roleB, 'permission_id' => Permission::first()->id,
            ]);
        }));

        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('role_permissions')->insert([
            'tenant_id' => $this->tenantA->id, 'role_id' => $this->roleB, 'permission_id' => Permission::first()->id,
        ])));
    }

    public function test_duplicate_assignments_are_rejected(): void
    {
        $this->prepare($this->tenantA, function () {
            foreach (['role_permissions' => 'role_id', 'user_roles' => 'user_id', 'user_branch_access' => 'user_id'] as $table => $column) {
                $id = $column === 'role_id' ? $this->roleA : $this->userA->id;
                $row = (array) DB::table($table)->where($column, $id)->first();
                unset($row['id']);

                $this->assertSqlState(self::UNIQUE_VIOLATION, fn () => DB::transaction(fn () => DB::table($table)->insert($row)));
            }
        });
    }

    public function test_email_is_unique_within_a_tenant_whatever_its_case(): void
    {
        $this->createUser($this->tenantB, 'user@a.test');

        $this->assertSqlState(self::UNIQUE_VIOLATION, fn () => $this->createUser($this->tenantA, ' USER@A.test'));

        // Without the model, uppercase is refused rather than stored as a second identity.
        $this->assertSqlState('23514', fn () => $this->prepare($this->tenantA, fn () => DB::table('users')
            ->insert([...$this->userRow($this->tenantA->id), 'email' => 'USER@a.test'])));
    }

    public function test_role_code_is_unique_within_a_tenant_only(): void
    {
        $this->asTenant($this->tenantA, fn () => $this->createRole('researcher'));
        $this->asTenant($this->tenantB, fn () => $this->createRole('researcher'));

        $this->assertSqlState(self::UNIQUE_VIOLATION, fn () => $this->asTenant($this->tenantA, fn () => $this->createRole('researcher')));
    }

    public function test_passwords_are_hashed_and_never_serialized(): void
    {
        $this->assertNotSame(self::PASSWORD, $this->passwordOf($this->userA));
        $this->assertTrue(Hash::check(self::PASSWORD, $this->passwordOf($this->userA)));
        $this->assertArrayNotHasKey('password', (clone $this->userA)->setRawAttributes(['password' => 'x'])->toArray());
    }

    public function test_privileged_fields_cannot_be_mass_assigned(): void
    {
        $user = (new User)->fill([
            'name' => 'X', 'tenant_id' => $this->tenantB->id, 'organization_wide_access' => true, 'is_active' => false, 'password' => 'x',
        ]);

        $this->assertNull($user->tenant_id);
        $this->assertNull($user->password);
        $this->assertFalse($user->organization_wide_access);
        $this->assertTrue($user->is_active);
        $this->assertFalse((new Role)->fill(['is_system' => true])->is_system);
    }

    public function test_users_cannot_be_deleted_by_the_application(): void
    {
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->asTenant($this->tenantA, fn () => $this->userA->delete()));
    }

    public function test_the_permission_catalogue_is_unique_and_read_only(): void
    {
        $this->assertGreaterThan(0, Permission::count());
        $this->assertSqlState(self::UNIQUE_VIOLATION, fn () => $this->owner()->table('permissions')
            ->insert(['code' => 'users.view', 'name' => 'X', 'module' => 'users']));

        $attempts = [
            fn () => DB::table('permissions')->insert(['code' => 'users.everything', 'name' => 'X', 'module' => 'users']),
            fn () => DB::table('permissions')->update(['name' => 'Changed']),
            fn () => DB::table('permissions')->delete(),
        ];

        foreach ($attempts as $attempt) {
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant($this->tenantA, $attempt));
        }
    }

    public function test_postgresql_protects_system_roles_from_the_application(): void
    {
        $this->withDatabaseTenant($this->tenantA, function () {
            $system = DB::table('roles')->where('is_system', true)->value('id');
            $this->assertNotNull($system);

            $this->assertSame(0, DB::table('roles')->where('id', $system)->update(['name' => 'Changed']));
            $this->assertSame(0, DB::table('roles')->where('id', $system)->delete());
            $this->assertSame(0, DB::table('role_permissions')->where('role_id', $system)->delete());
        });

        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('roles')
            ->insert(['tenant_id' => $this->tenantA->id, 'name' => 'X', 'code' => 'x', 'is_system' => true])));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('roles')
            ->where('id', $this->roleA)->update(['is_system' => true])));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('roles')
            ->where('is_system', true)->update(['is_system' => false])));

        // An extra permission on a system role, using one that it does not have yet.
        $extra = $this->owner()->table('permissions')->insertGetId(['code' => 'test.extra', 'name' => 'X', 'module' => 'test']);

        try {
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('role_permissions')->insert([
                'tenant_id' => $this->tenantA->id,
                'role_id' => DB::table('roles')->where('is_system', true)->value('id'),
                'permission_id' => $extra,
            ])));
        } finally {
            $this->owner()->table('permissions')->where('id', $extra)->delete();
        }
    }

    private function userRow(string $tenantId): array
    {
        return ['tenant_id' => $tenantId, 'name' => 'X', 'email' => 'x@example.test'];
    }
}
