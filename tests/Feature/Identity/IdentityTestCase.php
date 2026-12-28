<?php

namespace Tests\Feature\Identity;

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\IdentityProvisioner;
use App\Domain\Identity\Services\SignIns;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Events\GateEvaluated;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

    private bool $isInRequest = false;

    /** @var array<string, string> Secrets by user ID. */
    private array $secrets = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->securityLog = new TestHandler;
        config(['logging.channels.security' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
        Log::channel('security')->getLogger()->setHandlers([$this->securityLog]);

        // Services are called for many people here. As in a request, PostgreSQL is told who it is, when they are authorized.
        Event::listen(RouteMatched::class, fn () => $this->isInRequest = true);
        Event::listen(RequestHandled::class, fn () => $this->isInRequest = false);
        Event::listen(function (GateEvaluated $event) {
            if (! $this->isInRequest && $event->user?->tenant_id === $this->app->make(TenantContext::class)->id() && DB::getDefaultConnection() === 'pgsql') {
                $this->presentSignIn($event->user);
            }
        });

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
        return $this->prepare($tenant, function () use ($email, $permissions, $branches, $attributes) {
            $user = new User(['name' => $email, 'email' => $email]);
            $user->forceFill(Arr::except($attributes, 'password'))->save();
            $this->app->make(SignIns::class)->setPassword($user, $attributes['password'] ?? self::PASSWORD);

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
        return $this->prepare(null, function () use ($code, $permissions) {
            $role = Role::create(['name' => $code, 'code' => $code]);
            $ids = Permission::whereIn('code', $permissions)->pluck('id');
            $this->assertCount(count($permissions), $ids, 'Unknown permission in test.');
            $role->permissions()->attach($ids, ['tenant_id' => $role->tenant_id]);

            return $role;
        });
    }

    /** Call inside a tenant. */
    protected function attachRole(User $user, Role $role): void
    {
        $this->prepare(null, fn () => DB::table('user_roles')->insert(['tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'role_id' => $role->id]));
    }

    /**
     * Prepares data that the runtime role may not write without a person who may do it. Saved at once, also within a tenant.
     *
     * @param  ?Tenant  $tenant  Null for the present one.
     */
    protected function prepare(?Tenant $tenant, Closure $callback): mixed
    {
        $context = $this->app->make(TenantContext::class);

        return DB::usingConnection('pgsql_owner', function () use ($tenant, $callback, $context) {
            if (! $context->hasTenant()) {
                $result = $this->asTenant($tenant, $callback);
            } else {
                $this->assertTrue($tenant === null || $tenant->id === $context->id(), 'Another tenant is set.');
                $result = DB::transaction(function () use ($callback, $context) {
                    DB::select("select set_config('app.current_tenant_id', ?, true)", [$context->id()]);

                    return $callback();
                });
            }

            return $result instanceof Model ? $result->setConnection(null) : $result;
        });
    }

    /** What PostgreSQL keeps, and shows to no other role than the owner's. */
    protected function passwordOf(User $user): ?string
    {
        return $this->prepare(Tenant::on('pgsql_owner')->find($user->tenant_id), fn () => DB::table('user_passwords')->where('user_id', $user->id)->value('password_hash'));
    }

    /** Within a tenant, until its end or the next person. */
    protected function presentSignIn(User $user): void
    {
        $signIns = $this->app->make(SignIns::class);

        // Some tests go back to a version without sign-ins.
        if (DB::scalar("select to_regprocedure('public.current_actor()')") === null) {
            return;
        }

        if (! isset($this->secrets[$user->id]) || $signIns->present($this->secrets[$user->id]) === null) {
            $this->secrets[$user->id] = $this->openSignIn($user) ?? '';
            $signIns->present($this->secrets[$user->id]);
        }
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
