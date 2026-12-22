<?php

namespace App\Domain\Identity\Policies;

use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;

/** Roles apply to every branch, so changing them needs organization-wide access. */
class RolePolicy
{
    public function __construct(private readonly AccessControl $access) {}

    public function view(User $actor, Role $role): bool
    {
        return $actor->hasPermission('roles.view') && $role->tenant_id === $actor->tenant_id;
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('roles.manage') && $actor->hasOrganizationWideAccess();
    }

    public function update(User $actor, Role $role): bool
    {
        return $this->create($actor) && ! $role->is_system && $this->withinOwnPermissions($actor, $role);
    }

    public function delete(User $actor, Role $role): bool
    {
        return $this->update($actor, $role);
    }

    /** Handing out or taking away a role, on top of UserPolicy::assignRoles() for the user. */
    public function assign(User $actor, Role $role): bool
    {
        return $actor->hasPermission('roles.assign') && $this->withinOwnPermissions($actor, $role);
    }

    private function withinOwnPermissions(User $actor, Role $role): bool
    {
        return $role->tenant_id === $actor->tenant_id
            && $this->access->holdsAll($actor, $role->permissions()->pluck('code')->all());
    }
}
