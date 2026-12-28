<?php

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\PermissionCatalogue;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantDatabaseContext;
use App\Domain\Tenancy\TenantStatus;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Platform operations that no tenant user may perform. They use the owner connection,
 * so they work only where its credentials are configured. Row-level security still applies.
 */
class IdentityProvisioner
{
    private const CONNECTION = 'pgsql_owner';

    public function __construct(
        private readonly TenantDatabaseContext $database,
        private readonly SecurityLog $log,
        private readonly SignIns $signIns,
    ) {}

    /** Writes the catalogue and gives new permissions to each active tenant's administrator role. */
    public function syncPermissions(): void
    {
        DB::usingConnection(self::CONNECTION, function () {
            foreach (PermissionCatalogue::PERMISSIONS as $code => $name) {
                Permission::updateOrCreate(['code' => $code], ['name' => $name, 'module' => strstr($code, '.', true)]);
            }
        });

        $tenants = Tenant::on(self::CONNECTION)->where('status', TenantStatus::Active)->pluck('id');

        foreach ($tenants as $tenantId) {
            $this->forTenant($tenantId, function () {
                $role = Role::firstWhere(['code' => Role::ADMINISTRATOR, 'is_system' => true]);

                if ($role !== null) {
                    $this->grantEverything($role);
                }
            });
        }
    }

    public function createAdministrator(Tenant $tenant, string $name, string $email, string $password): User
    {
        return $this->forTenant($tenant->id, function () use ($name, $email, $password) {
            $role = Role::firstWhere('code', Role::ADMINISTRATOR);

            // Never turn a role the tenant made for itself into an administrator role.
            if ($role !== null && ! $role->is_system) {
                throw new RuntimeException('The administrator role code is taken by a role that is not a system role.');
            }

            if ($role === null) {
                $role = new Role(['name' => 'Organization Administrator', 'code' => Role::ADMINISTRATOR]);
                $role->forceFill(['is_system' => true])->save();
            }

            $this->grantEverything($role);

            $user = new User(['name' => $name, 'email' => $email]);
            $user->forceFill(['organization_wide_access' => true])->save();
            $this->signIns->setPassword($user, $password);

            DB::table('user_roles')->insert([
                'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'role_id' => $role->id,
            ]);

            $this->log->changed('user.administrator_provisioned', ['user_id' => $user->id]);

            return $user;
        });
    }

    private function grantEverything(Role $role): void
    {
        DB::table('role_permissions')->insertOrIgnore(Permission::pluck('id')->map(fn (string $id) => [
            'tenant_id' => $role->tenant_id, 'role_id' => $role->id, 'permission_id' => $id,
        ])->all());
    }

    private function forTenant(string $tenantId, Closure $callback): mixed
    {
        return DB::usingConnection(self::CONNECTION, fn () => $this->database->run($tenantId, $callback));
    }
}
