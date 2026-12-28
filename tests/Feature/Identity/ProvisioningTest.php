<?php

namespace Tests\Feature\Identity;

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\PermissionCatalogue;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantDatabaseContext;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class ProvisioningTest extends IdentityTestCase
{
    public function test_the_command_creates_an_administrator_for_one_tenant(): void
    {
        $this->artisan('identity:create-administrator', ['tenant' => 'charity-b', 'name' => 'First', 'email' => 'First@B.test'])
            ->expectsQuestion('Password', self::PASSWORD)
            ->expectsQuestion('Repeat the password', self::PASSWORD)
            ->assertSuccessful();

        $this->assertSame('pgsql', DB::getDefaultConnection());

        $this->asTenant($this->tenantB, function () {
            $user = User::firstWhere('email', 'first@b.test');
            $this->assertTrue(Hash::check(self::PASSWORD, $this->passwordOf($user)));
            $this->assertTrue($user->hasOrganizationWideAccess());
            $this->assertTrue($user->hasPermission('roles.manage'));
            $this->assertTrue($user->roles()->first()->is_system);
        });
        $this->asTenant($this->tenantA, fn () => $this->assertNull(User::firstWhere('email', 'first@b.test')));
    }

    public function test_the_command_refuses_bad_input(): void
    {
        $command = fn (string $tenant, string $email) => $this->artisan('identity:create-administrator', ['tenant' => $tenant, 'name' => 'X', 'email' => $email]);

        $command('unknown', 'x@a.test')->assertFailed();
        $command('charity-a', 'x@a.test')->expectsQuestion('Password', 'short')->assertFailed();
        $command('charity-a', 'x@a.test')->expectsQuestion('Password', self::PASSWORD)->expectsQuestion('Repeat the password', 'other')->assertFailed();
        $command('charity-a', 'admin@a.test')->expectsQuestion('Password', self::PASSWORD)->expectsQuestion('Repeat the password', self::PASSWORD)->assertFailed();

        $this->asTenant($this->tenantA, fn () => $this->assertSame(1, User::count()));
    }

    public function test_provisioning_never_promotes_a_tenants_own_role(): void
    {
        $this->asTenant($this->tenantB, fn () => $this->createRole(Role::ADMINISTRATOR));

        $this->expectException(RuntimeException::class);
        $this->createAdministrator($this->tenantB, 'admin@b.test');
    }

    public function test_new_permissions_reach_administrator_roles_only(): void
    {
        $this->asTenant($this->tenantA, fn () => $this->createRole('own', ['users.view']));
        // Remove one permission as if it had just been added to the catalogue.
        DB::usingConnection('pgsql_owner', fn () => $this->app->make(TenantDatabaseContext::class)->run($this->tenantA->id, fn () => DB::table('role_permissions')
            ->where('permission_id', Permission::firstWhere('code', 'reports.view')->id)->delete()));

        $this->asTenant($this->tenantA, fn () => $this->assertFalse($this->admin->hasPermission('reports.view')));

        $this->seed(PermissionSeeder::class);

        $this->asTenant($this->tenantA, function () {
            $this->assertTrue($this->admin->hasPermission('reports.view'));
            $this->assertSame(['users.view'], Role::firstWhere('code', 'own')->permissions()->pluck('code')->all());
        });
        $this->assertSame(count(PermissionCatalogue::PERMISSIONS), Permission::count());
    }

    public function test_development_seeders_can_run_twice(): void
    {
        config(['identity.development_password' => self::PASSWORD]);

        $count = fn () => $this->owner()->transaction(function () {
            $this->owner()->select("select set_config('app.current_tenant_id', (select id::text from tenants where slug = 'demo-a'), true)");

            return array_map(fn (string $table) => $this->owner()->table($table)->count(), ['users', 'roles', 'role_permissions', 'user_roles', 'user_branch_access']);
        });

        $this->seed(DatabaseSeeder::class);
        $first = $count();
        $this->seed(DatabaseSeeder::class);

        $this->assertSame([6, 6], array_slice($first, 0, 2));
        $this->assertSame($first, $count());
    }

    public function test_no_sample_users_are_created_without_a_password(): void
    {
        config(['identity.development_password' => null]);
        $this->seed(DatabaseSeeder::class);

        $tenant = Tenant::on('pgsql_owner')->firstWhere('slug', 'demo-a');
        $this->asTenant($tenant, function () {
            $this->assertSame(0, User::count());
            $this->assertSame(5, Role::count());
        });
    }
}
