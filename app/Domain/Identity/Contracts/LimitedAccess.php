<?php

namespace App\Domain\Identity\Contracts;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;

/** A record that needs more than the permission and its branch, such as being assigned to it. */
interface LimitedAccess extends BranchScoped
{
    public function admits(User $user, string $permission, AccessControl $access): bool;
}
