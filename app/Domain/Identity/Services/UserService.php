<?php

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Manages user accounts on behalf of an actor. Each method checks the actor's authority. */
class UserService
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly SecurityLog $log,
        private readonly SignIns $signIns,
    ) {}

    /** Creates a user limited to the given branches. Without any, the actor needs organization-wide access. */
    public function create(User $actor, array $attributes, array $branchIds = []): User
    {
        Gate::forUser($actor)->authorize('create', User::class);

        $data = $this->validate($attributes, required: true);
        $branchId = $data['branch_id'] ?? null;
        $branchIds = array_values(array_unique($branchIds));

        if ($branchIds === [] && ! $this->access->hasOrganizationWideAccess($actor)) {
            throw new AuthorizationException('You must place the user in one of your branches.');
        }

        $this->ensureBranches($actor, array_filter([...$branchIds, $branchId]));

        return DB::transaction(function () use ($actor, $data, $branchId, $branchIds) {
            $user = new User(['name' => $data['name'], 'email' => $data['email']]);
            $user->forceFill(['branch_id' => $branchId])->save();

            DB::table('user_branch_access')->insert(array_map(fn (string $id) => [
                'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'branch_id' => $id,
            ], $branchIds));
            $this->signIns->setPassword($user, $data['password']);

            $this->log->changed('user.created', [
                'actor_id' => $actor->id, 'user_id' => $user->id, 'branch_ids' => $branchIds,
            ]);

            return $user;
        });
    }

    /** Changes profile fields. A new password ends the user's other sessions. */
    public function update(User $actor, User $user, array $attributes): User
    {
        Gate::forUser($actor)->authorize('update', $user);

        $data = $this->validate($attributes, required: false, user: $user);

        if (isset($data['branch_id'])) {
            $this->ensureBranches($actor, [$data['branch_id']]);
        }

        return DB::transaction(function () use ($actor, $user, $data) {
            $user->forceFill(Arr::except($data, 'password'))->save();

            if (isset($data['password'])) {
                $this->signIns->setPassword($user, $data['password']);
            }

            $this->log->changed('user.updated', [
                'actor_id' => $actor->id, 'user_id' => $user->id,
                'fields' => [...array_keys($user->getChanges()), ...(isset($data['password']) ? ['password'] : [])],
            ]);

            return $user;
        });
    }

    /** Takes effect on the user's next request. Roles and branches are kept for the record. */
    public function deactivate(User $actor, User $user): void
    {
        $this->setActive($actor, $user, false);
    }

    public function reactivate(User $actor, User $user): void
    {
        $this->setActive($actor, $user, true);
    }

    private function setActive(User $actor, User $user, bool $active): void
    {
        Gate::forUser($actor)->authorize('deactivate', $user);

        DB::transaction(function () use ($actor, $user, $active) {
            // Not save(), which would skip the write if this copy of the model is out of date.
            User::whereKey($user->id)->update(['is_active' => $active]);
            $user->refresh();
            $this->log->changed($active ? 'user.reactivated' : 'user.deactivated', [
                'actor_id' => $actor->id, 'user_id' => $user->id,
            ]);
        });
    }

    private function validate(array $attributes, bool $required, ?User $user = null): array
    {
        if (is_string($attributes['email'] ?? null)) {
            $attributes['email'] = User::normalizeEmail($attributes['email']);
        }

        $presence = $required ? ['required'] : ['sometimes', 'required'];

        // Unlisted keys, such as tenant_id or organization_wide_access, are dropped.
        return Validator::make($attributes, [
            'name' => [...$presence, 'string', 'max:255'],
            'email' => [...$presence, 'string', 'email', 'max:255', Rule::unique('users')->ignore($user?->id)],
            'password' => [...$presence, 'string', self::passwordRule()],
            'branch_id' => ['sometimes', 'nullable', 'uuid'],
        ])->validate();
    }

    /** Bcrypt ignores everything after 72 bytes. */
    public static function passwordRule(): Password
    {
        return Password::min(12)->max(72);
    }

    private function ensureBranches(User $actor, array $branchIds): void
    {
        foreach ($branchIds as $branchId) {
            if (! $this->access->hasBranchAccess($actor, $branchId)) {
                throw new AuthorizationException('You can only use branches that you have access to.');
            }
        }
    }
}
