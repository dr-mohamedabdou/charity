<?php

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Contracts\BranchScoped;
use App\Domain\Identity\Contracts\LimitedAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Answers what a user may do in the current tenant.
 *
 * Every answer is read from the database, never cached or taken from the model, so
 * a change applies to the next check. Without a matching tenant context, all are "no".
 */
class AccessControl
{
    public function __construct(private readonly TenantContext $context) {}

    public function hasPermission(User $user, string $code): bool
    {
        return $this->activeUser($user)
            && $this->permissionsOf($user)
                ->where('roles.is_active', true)
                ->where('permissions.code', $code)
                ->exists();
    }

    /** @return list<string> Codes the user can use now. */
    public function permissionCodes(User $user): array
    {
        if (! $this->activeUser($user)) {
            return [];
        }

        return $this->permissionsOf($user)->where('roles.is_active', true)
            ->distinct()->orderBy('permissions.code')->pluck('permissions.code')->all();
    }

    /** @return list<string> IDs of the active roles the user has now. */
    public function activeRoleIds(User $user): array
    {
        if (! $this->activeUser($user)) {
            return [];
        }

        return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.tenant_id', $user->tenant_id)->where('user_roles.user_id', $user->id)
            ->where('roles.is_active', true)->pluck('roles.id')->all();
    }

    public function hasOrganizationWideAccess(User $user): bool
    {
        return $this->activeUser($user)
            && $this->userRow($user)->where('organization_wide_access', true)->exists();
    }

    public function hasBranchAccess(User $user, string $branchId): bool
    {
        // The branch lookup also stops organization-wide users at the tenant boundary.
        return Str::isUuid($branchId)
            && $this->activeUser($user)
            && DB::table('branches')->where('tenant_id', $user->tenant_id)->where('id', $branchId)->exists()
            && ($this->hasOrganizationWideAccess($user)
                || $this->branchGrants($user)->where('branch_id', $branchId)->exists());
    }

    /** The full decision for one record: permission, tenant, branch and any limit of its own. */
    public function allows(User $user, string $permission, mixed $target): bool
    {
        if (! $this->hasPermission($user, $permission)) {
            return false;
        }

        if ($target instanceof Branch) {
            return $this->hasBranchAccess($user, (string) $target->id);
        }

        // Anything whose branch cannot be determined is refused.
        if (! $target instanceof BranchScoped || $target->tenantId() !== $user->tenant_id) {
            return false;
        }

        if ($target instanceof LimitedAccess && ! $target->admits($user, $permission, $this)) {
            return false;
        }

        return $target->branchId() === null
            ? $this->hasOrganizationWideAccess($user)
            : $this->hasBranchAccess($user, $target->branchId());
    }

    /** Limits a list to the branches the user can reach. Records without a branch need organization-wide access. */
    public function limitToBranches(Builder $query, User $user, string $column = 'branch_id'): Builder
    {
        if ($this->hasOrganizationWideAccess($user)) {
            return $query;
        }

        if (! $this->activeUser($user)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn($query->qualifyColumn($column), $this->branchGrants($user)->select('branch_id'));
    }

    /**
     * Whether the actor's own access covers all of the target's, and so may be used to
     * manage it. Otherwise resetting an administrator's password would be a way to become one.
     */
    public function covers(User $actor, User $target): bool
    {
        if (! $this->activeUser($actor) || $target->tenant_id !== $actor->tenant_id) {
            return false;
        }

        // Permissions of inactive roles count, because the role can be reactivated.
        $targetPermissions = $this->permissionsOf($target)->distinct()->pluck('permissions.code')->all();

        return $this->holdsAll($actor, $targetPermissions) && $this->coversBranches($actor, $target);
    }

    /** @param  list<string>  $codes */
    public function holdsAll(User $user, array $codes): bool
    {
        return array_diff($codes, $this->permissionCodes($user)) === [];
    }

    private function coversBranches(User $actor, User $target): bool
    {
        if ($this->hasOrganizationWideAccess($actor)) {
            return true;
        }

        $row = $this->userRow($target)->first(['branch_id', 'organization_wide_access']);

        if ($row === null || $row->organization_wide_access) {
            return false;
        }

        $targetBranches = $this->branchGrants($target)->pluck('branch_id')->push($row->branch_id)->filter();

        // A user without any branch belongs to the organization, not to a branch manager.
        return $targetBranches->isNotEmpty()
            && $targetBranches->diff($this->branchGrants($actor)->pluck('branch_id'))->isEmpty();
    }

    private function activeUser(User $user): bool
    {
        return $this->context->hasTenant()
            && $user->tenant_id === $this->context->id()
            && $this->userRow($user)->where('is_active', true)->exists();
    }

    private function userRow(User $user): QueryBuilder
    {
        return DB::table('users')->where('tenant_id', $user->tenant_id)->where('id', $user->id);
    }

    private function branchGrants(User $user): QueryBuilder
    {
        return DB::table('user_branch_access')->where('tenant_id', $user->tenant_id)->where('user_id', $user->id);
    }

    private function permissionsOf(User $user): QueryBuilder
    {
        return DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('user_roles.tenant_id', $user->tenant_id)
            ->where('user_roles.user_id', $user->id);
    }
}
