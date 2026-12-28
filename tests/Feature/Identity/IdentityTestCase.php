<?php

namespace Tests\Feature\Identity;

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\IdentityProvisioner;
use App\Domain\Identity\Services\SignIns;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Tests\Feature\Tenancy\TenancyTestCase;

/** Tenant A has administrator $admin; other users are added by each test. */
abstract class IdentityTestCase extends TenancyTestCase
{
    protected const PASSWORD = 'correct horse battery';

    protected const UNIQUE_VIOLATION = '23505';

    protected const FOREIGN_KEY_VIOLATION = '23503';

    protected const INSUFFICIENT_PRIVILEGE = '42501';

    protected User $admin;

    protected TestHandler $securityLog;

    protected function setUp(): void
    {
        parent::setUp();

        $this->securityLog = new TestHandler;
        config(['logging.channels.security' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
        Log::channel('security')->getLogger()->setHandlers([$this->securityLog]);

        $this->app->make(IdentityProvisioner::class)->syncPermissions();
        $this->admin = $this->createAdministrator($this->tenantA, 'admin@a.test');
    }

    protected function createAdministrator(Tenant $tenant, string $email): User
    {
        return $this->app->make(IdentityProvisioner::class)
            ->createAdministrator($tenant, 'Administrator', $email, self::PASSWORD)
            ->setConnection(null);
    }

    /** Writes directly, without the services under test. */
    protected function createUser(Tenant $tenant, string $email, array $permissions = [], array $branches = [], array $attributes = []): User
    {
        return $this->asTenant($tenant, function () use ($email, $permissions, $branches, $attributes) {
            $user = new User(['name' => $email, 'email' => $email]);
            $user->forceFill(['password' => self::PASSWORD, ...$attributes])->save();

            if ($permissions !== []) {
                $this->attachRole($user, $this->createRole('role-'.str_replace(['@', '.'], '-', $email), $permissions));
            }

            foreach ($branches as $code) {
                DB::table('user_branch_access')->insert([
                    'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'branch_id' => $this->branches[$code],
                ]);
            }

            return $user;
        });
    }

    /** Call inside a tenant. */
    protected function createRole(string $code, array $permissions = []): Role
    {
        $role = Role::create(['name' => $code, 'code' => $code]);
        $ids = Permission::whereIn('code', $permissions)->pluck('id');
        $this->assertCount(count($permissions), $ids, 'Unknown permission in test.');
        $role->permissions()->attach($ids, ['tenant_id' => $role->tenant_id]);

        return $role;
    }

    /** Call inside a tenant. */
    protected function attachRole(User $user, Role $role): void
    {
        DB::table('user_roles')->insert(['tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'role_id' => $role->id]);
    }

    /** Requests from now on are made as this user, who really signed in as far as PostgreSQL knows. */
    protected function signedInAs(User $user): static
    {
        return $this->withSession([SignIns::SESSION_KEY => $this->openSignIn($user)])->actingAs($user);
    }

    /** Skips only the checking of the password. */
    protected function openSignIn(User $user): ?string
    {
        $signIns = $this->app->make(SignIns::class);
        $found = $signIns->findPassword($user->tenant_id, $user->email);

        return $found === null ? null : $signIns->open((clone $user)->setRawAttributes([...$user->getAttributes(), 'password' => $found->password_hash]));
    }

    protected function assertForbidden(callable $callback, string $message = ''): void
    {
        try {
            $callback();
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected the action to be refused. '.$message);
    }
}
