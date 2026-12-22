<?php

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Branch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Gives and removes roles and branches on behalf of an actor, who can never hand out more than they have. */
class UserAccessService
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly SecurityLog $log,
    ) {}

    public function assignRole(User $actor, User $user, Role $role): void
    {
        $this->authorizeRole($actor, $user, $role);

        $this->link('user_roles', $actor, $user, ['role_id' => $role->id], 'user.role_assigned');
    }

    public function revokeRole(User $actor, User $user, Role $role): void
    {
        $this->authorizeRole($actor, $user, $role);

        $this->unlink('user_roles', $actor, $user, ['role_id' => $role->id], 'user.role_revoked');
    }

    public function grantBranch(User $actor, User $user, Branch $branch): void
    {
        $this->authorizeBranch($actor, $user, $branch);

        $this->link('user_branch_access', $actor, $user, ['branch_id' => $branch->id], 'user.branch_granted');
    }

    public function revokeBranch(User $actor, User $user, Branch $branch): void
    {
        $this->authorizeBranch($actor, $user, $branch);

        $this->unlink('user_branch_access', $actor, $user, ['branch_id' => $branch->id], 'user.branch_revoked');
    }

    public function setOrganizationWideAccess(User $actor, User $user, bool $granted): void
    {
        Gate::forUser($actor)->authorize('assignBranches', $user);

        if (! $this->access->hasOrganizationWideAccess($actor)) {
            throw new AuthorizationException('Only users with organization-wide access can change it for others.');
        }

        DB::transaction(function () use ($actor, $user, $granted) {
            // Not save(), which would skip the write if this copy of the model is out of date.
            User::whereKey($user->id)->update(['organization_wide_access' => $granted]);
            $user->refresh();
            $this->log->changed($granted ? 'user.organization_access_granted' : 'user.organization_access_revoked', [
                'actor_id' => $actor->id, 'user_id' => $user->id,
            ]);
        });
    }

    private function authorizeRole(User $actor, User $user, Role $role): void
    {
        Gate::forUser($actor)->authorize('assignRoles', $user);
        Gate::forUser($actor)->authorize('assign', $role);
    }

    private function authorizeBranch(User $actor, User $user, Branch $branch): void
    {
        Gate::forUser($actor)->authorize('assignBranches', $user);
        Gate::forUser($actor)->authorize('branches.assign', $branch);
    }

    private function link(string $table, User $actor, User $user, array $key, string $event): void
    {
        DB::transaction(function () use ($table, $actor, $user, $key, $event) {
            $added = DB::table($table)->insertOrIgnore([
                'tenant_id' => $user->tenant_id, 'user_id' => $user->id, ...$key,
            ]);

            if ($added > 0) {
                $this->log->changed($event, ['actor_id' => $actor->id, 'user_id' => $user->id, ...$key]);
            }
        });
    }

    private function unlink(string $table, User $actor, User $user, array $key, string $event): void
    {
        DB::transaction(function () use ($table, $actor, $user, $key, $event) {
            $removed = DB::table($table)->where(['tenant_id' => $user->tenant_id, 'user_id' => $user->id, ...$key])->delete();

            if ($removed > 0) {
                $this->log->changed($event, ['actor_id' => $actor->id, 'user_id' => $user->id, ...$key]);
            }
        });
    }
}
