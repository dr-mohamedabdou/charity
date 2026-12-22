<?php

namespace App\Domain\Identity\Policies;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;

/** Nobody may manage a user whose access exceeds their own, or change their own access. */
class UserPolicy
{
    public function __construct(private readonly AccessControl $access) {}

    public function view(User $actor, User $user): bool
    {
        return $this->mayManage($actor, $user, 'users.view');
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('users.create');
    }

    public function update(User $actor, User $user): bool
    {
        return $this->mayManage($actor, $user, 'users.update');
    }

    public function deactivate(User $actor, User $user): bool
    {
        return ! $actor->is($user) && $this->mayManage($actor, $user, 'users.deactivate');
    }

    public function assignRoles(User $actor, User $user): bool
    {
        return ! $actor->is($user) && $this->mayManage($actor, $user, 'roles.assign');
    }

    public function assignBranches(User $actor, User $user): bool
    {
        return ! $actor->is($user) && $this->mayManage($actor, $user, 'branches.assign');
    }

    private function mayManage(User $actor, User $user, string $permission): bool
    {
        return $actor->hasPermission($permission) && $this->access->covers($actor, $user);
    }
}
