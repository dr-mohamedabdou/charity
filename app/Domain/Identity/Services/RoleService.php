<?php

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Changes a tenant's roles on behalf of an actor. Each method checks the actor's authority. */
class RoleService
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly SecurityLog $log,
    ) {}

    /** @param  list<string>  $permissionCodes */
    public function create(User $actor, array $attributes, array $permissionCodes = []): Role
    {
        Gate::forUser($actor)->authorize('create', Role::class);

        $data = Validator::make($attributes, [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:100', 'regex:/\A[a-z0-9]+(-[a-z0-9]+)*\z/', Rule::notIn([Role::ADMINISTRATOR]), Rule::unique('roles')],
            'description' => ['nullable', 'string'],
        ])->validate();

        return DB::transaction(function () use ($actor, $data, $permissionCodes) {
            $role = Role::create($data);
            $this->log->changed('role.created', ['actor_id' => $actor->id, 'role_id' => $role->id]);
            $this->replacePermissions($actor, $role, $permissionCodes);

            return $role;
        });
    }

    public function update(User $actor, Role $role, array $attributes): Role
    {
        Gate::forUser($actor)->authorize('update', $role);

        $data = Validator::make($attributes, [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ])->validate();

        return DB::transaction(function () use ($actor, $role, $data) {
            $role->update($data);
            $this->log->changed('role.updated', [
                'actor_id' => $actor->id, 'role_id' => $role->id, 'fields' => array_keys($role->getChanges()),
            ]);

            return $role;
        });
    }

    /** @param  list<string>  $codes  The role's complete new set. */
    public function syncPermissions(User $actor, Role $role, array $codes): void
    {
        Gate::forUser($actor)->authorize('update', $role);

        DB::transaction(fn () => $this->replacePermissions($actor, $role, $codes));
    }

    /** Fails while the role is still assigned to anyone. */
    public function delete(User $actor, Role $role): void
    {
        Gate::forUser($actor)->authorize('delete', $role);

        if ($role->users()->exists()) {
            throw ValidationException::withMessages(['role' => 'This role is still assigned to users.']);
        }

        if (DB::table('approval_workflow_steps')->where('role_id', $role->id)->exists()) {
            throw ValidationException::withMessages(['role' => 'This role is part of an approval workflow. Deactivate it instead.']);
        }

        DB::transaction(function () use ($actor, $role) {
            $role->delete();
            $this->log->changed('role.deleted', ['actor_id' => $actor->id, 'role_id' => $role->id]);
        });
    }

    private function replacePermissions(User $actor, Role $role, array $codes): void
    {
        $codes = array_values(array_unique($codes));

        if (! $this->access->holdsAll($actor, $codes)) {
            throw new AuthorizationException('You can only grant permissions that you hold.');
        }

        $wanted = Permission::query()->whereIn('code', $codes)->pluck('id', 'code');
        $current = $role->permissions()->pluck('permissions.id', 'code');
        $added = $wanted->diffKeys($current);
        $removed = $current->diffKeys($wanted);

        DB::table('role_permissions')->insertOrIgnore($added->values()->map(fn (string $id) => [
            'tenant_id' => $role->tenant_id, 'role_id' => $role->id, 'permission_id' => $id,
        ])->all());

        // PostgreSQL checks each of them. If it is the actor's own role, the right to do this goes last.
        foreach ($removed->partition(fn (string $id, string $code) => $code !== 'roles.manage') as $part) {
            DB::table('role_permissions')->where('role_id', $role->id)->whereIn('permission_id', $part->values())->delete();
        }

        if ($added->isNotEmpty() || $removed->isNotEmpty()) {
            $this->log->changed('role.permissions_changed', [
                'actor_id' => $actor->id,
                'role_id' => $role->id,
                'added' => $added->keys()->all(),
                'removed' => $removed->keys()->all(),
            ]);
        }
    }
}
