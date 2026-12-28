<?php

namespace Tests\Feature\Identity;

use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\RoleService;
use App\Domain\Identity\Services\UserAccessService;
use App\Domain\Identity\Services\UserService;
use App\Domain\Tenancy\Models\Branch;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** Managing users, roles and branches, and the ways someone might use that to gain access. */
class PrivilegeEscalationTest extends IdentityTestCase
{
    private const MANAGER_PERMISSIONS = [
        'users.view', 'users.create', 'users.update', 'users.deactivate', 'roles.view', 'roles.manage', 'roles.assign', 'branches.assign',
    ];

    private User $manager;

    private User $worker;

    private UserService $users;

    private RoleService $roles;

    private UserAccessService $assignments;

    protected function setUp(): void
    {
        parent::setUp();

        // Holds every management permission, but only in branch A1.
        $this->manager = $this->createUser($this->tenantA, 'manager@a.test', self::MANAGER_PERMISSIONS, ['A1']);
        $this->worker = $this->createUser($this->tenantA, 'worker@a.test', [], ['A1']);

        $this->users = $this->app->make(UserService::class);
        $this->roles = $this->app->make(RoleService::class);
        $this->assignments = $this->app->make(UserAccessService::class);
    }

    public function test_an_administrator_can_manage_access(): void
    {
        $this->asTenant($this->tenantA, function () {
            $role = $this->roles->create($this->admin, ['name' => 'Researcher', 'code' => 'researcher'], ['beneficiaries.view']);
            $user = $this->users->create($this->admin, $this->newUser(), [$this->branches['A1']]);

            $this->assignments->assignRole($this->admin, $user, $role);
            $this->assignments->assignRole($this->admin, $user, $role);
            $this->assertTrue($user->hasPermission('beneficiaries.view'));

            $this->roles->syncPermissions($this->admin, $role, ['reports.view']);
            $this->assertFalse($user->hasPermission('beneficiaries.view'));
            $this->assertTrue($user->hasPermission('reports.view'));

            $this->assignments->grantBranch($this->admin, $user, $this->branch('A2'));
            $this->assignments->revokeBranch($this->admin, $user, $this->branch('A1'));
            $this->assertTrue($user->hasBranchAccess($this->branches['A2']));
            $this->assertFalse($user->hasBranchAccess($this->branches['A1']));

            $this->assignments->setOrganizationWideAccess($this->admin, $user, true);
            $this->assertTrue($user->hasBranchAccess($this->branches['A1']));
            $this->assignments->setOrganizationWideAccess($this->admin, $user, false);
            $this->assertFalse($user->hasBranchAccess($this->branches['A1']));

            $this->assignments->revokeRole($this->admin, $user, $role);
            $this->assertFalse($user->hasPermission('reports.view'));
        });
    }

    public function test_a_branch_manager_can_manage_users_of_their_branch(): void
    {
        $this->asTenant($this->tenantA, function () {
            $role = $this->createRole('viewer', ['users.view']);
            $user = $this->users->create($this->manager, $this->newUser(), [$this->branches['A1']]);

            $this->assignments->assignRole($this->manager, $user, $role);
            $this->users->update($this->manager, $user, ['name' => 'Renamed']);
            $this->users->deactivate($this->manager, $user);

            $this->assertFalse($user->fresh()->is_active);
        });
    }

    public function test_nobody_can_grant_more_than_they_hold(): void
    {
        $this->asTenant($this->tenantA, function () {
            $finance = $this->createRole('finance', ['financial_accounts.manage']);
            $system = Role::firstWhere('is_system', true);

            $this->assertForbidden(fn () => $this->assignments->assignRole($this->manager, $this->worker, $finance));
            $this->assertForbidden(fn () => $this->assignments->assignRole($this->manager, $this->worker, $system));
            $this->assertForbidden(fn () => $this->assignments->grantBranch($this->manager, $this->worker, $this->branch('A2')));
            $this->assertForbidden(fn () => $this->assignments->setOrganizationWideAccess($this->manager, $this->worker, true));

            // Adding a permission to a role, even with organization-wide access.
            $this->prepare(null, fn () => User::whereKey($this->manager->id)->update(['organization_wide_access' => true]));
            $own = $this->createRole('own', ['users.view']);
            $this->assertForbidden(fn () => $this->roles->syncPermissions($this->manager, $own, ['users.view', 'financial_accounts.manage']));
            $this->assertForbidden(fn () => $this->roles->create($this->manager, ['name' => 'X', 'code' => 'x'], ['financial_accounts.manage']));
            $this->assertForbidden(fn () => $this->roles->create($this->manager, ['name' => 'X', 'code' => 'x'], ['made.up']));
            $this->assertForbidden(fn () => $this->roles->update($this->manager, $finance, ['is_active' => false]));

            $this->assertSame(['users.view'], $own->permissions()->pluck('code')->all());
            $this->assertFalse(Role::where('code', 'x')->exists());
        });
    }

    public function test_nobody_can_change_their_own_access(): void
    {
        $this->asTenant($this->tenantA, function () {
            $role = $this->createRole('viewer', ['users.view']);

            foreach ([$this->manager, $this->admin] as $actor) {
                $this->assertForbidden(fn () => $this->assignments->assignRole($actor, $actor, $role));
                $this->assertForbidden(fn () => $this->assignments->revokeRole($actor, $actor, $actor->roles()->first()));
                $this->assertForbidden(fn () => $this->assignments->grantBranch($actor, $actor, $this->branch('A1')));
                $this->assertForbidden(fn () => $this->assignments->setOrganizationWideAccess($actor, $actor, true));
                $this->assertForbidden(fn () => $this->users->deactivate($actor, $actor));
            }
        });
    }

    public function test_users_with_more_access_cannot_be_managed(): void
    {
        $everyBranch = $this->createUser($this->tenantA, 'both@a.test', [], ['A1', 'A2']);
        $noBranch = $this->createUser($this->tenantA, 'none@a.test');
        $finance = $this->createUser($this->tenantA, 'finance@a.test', ['financial_accounts.manage'], ['A1']);

        $this->asTenant($this->tenantA, function () use ($everyBranch, $noBranch, $finance) {
            // Including permissions that are only dormant, because the role can be reactivated.
            $this->prepare(null, fn () => $finance->roles()->update(['is_active' => false]));

            foreach ([$this->admin, $everyBranch, $noBranch, $finance] as $target) {
                $this->assertForbidden(fn () => $this->users->update($this->manager, $target, ['password' => 'taken over password']), $target->email);
                $this->assertForbidden(fn () => $this->users->deactivate($this->manager, $target), $target->email);
                $this->assertFalse($this->manager->can('view', $target));
            }

            $this->assertTrue(Hash::check(self::PASSWORD, $this->passwordOf($this->admin)));
            $this->assertTrue($this->manager->can('view', $this->worker));
        });
    }

    public function test_every_action_needs_its_permission(): void
    {
        $powerless = $this->createUser($this->tenantA, 'powerless@a.test', ['users.view'], [], ['organization_wide_access' => true]);

        $this->asTenant($this->tenantA, function () use ($powerless) {
            $role = $this->createRole('empty');

            $actions = [
                fn () => $this->users->create($powerless, $this->newUser(), [$this->branches['A1']]),
                fn () => $this->users->update($powerless, $this->worker, ['name' => 'X']),
                fn () => $this->users->deactivate($powerless, $this->worker),
                fn () => $this->users->reactivate($powerless, $this->worker),
                fn () => $this->roles->create($powerless, ['name' => 'X', 'code' => 'x']),
                fn () => $this->roles->update($powerless, $role, ['name' => 'X']),
                fn () => $this->roles->syncPermissions($powerless, $role, []),
                fn () => $this->roles->delete($powerless, $role),
                fn () => $this->assignments->assignRole($powerless, $this->worker, $role),
                fn () => $this->assignments->revokeRole($powerless, $this->worker, $role),
                fn () => $this->assignments->grantBranch($powerless, $this->worker, $this->branch('A2')),
                fn () => $this->assignments->revokeBranch($powerless, $this->worker, $this->branch('A1')),
                fn () => $this->assignments->setOrganizationWideAccess($powerless, $this->worker, true),
            ];

            foreach ($actions as $index => $action) {
                $this->assertForbidden($action, "Action {$index}");
            }
        });
    }

    public function test_roles_need_organization_wide_access_to_change(): void
    {
        $this->asTenant($this->tenantA, function () {
            $this->assertTrue($this->manager->hasPermission('roles.manage'));
            $this->assertForbidden(fn () => $this->roles->create($this->manager, ['name' => 'X', 'code' => 'x']));
            $this->assertForbidden(fn () => $this->roles->update($this->manager, $this->createRole('empty'), ['name' => 'X']));
        });
    }

    public function test_system_roles_and_roles_in_use_are_protected(): void
    {
        $this->asTenant($this->tenantA, function () {
            $system = Role::firstWhere('is_system', true);
            $this->assertForbidden(fn () => $this->roles->update($this->admin, $system, ['name' => 'X']));
            $this->assertForbidden(fn () => $this->roles->syncPermissions($this->admin, $system, []));
            $this->assertForbidden(fn () => $this->roles->delete($this->admin, $system));

            $this->attachRole($this->worker, $used = $this->createRole('used', ['users.view']));

            try {
                $this->roles->delete($this->admin, $used);
                $this->fail('A role in use was deleted.');
            } catch (ValidationException) {
            }

            $this->assertTrue($this->worker->hasPermission('users.view'));

            $this->roles->delete($this->admin, $unused = $this->createRole('unused', ['users.view']));
            $this->assertNull($unused->fresh());
        });
    }

    public function test_new_users_are_validated_and_cannot_be_given_privileges_by_input(): void
    {
        $this->asTenant($this->tenantA, function () {
            $user = $this->users->create($this->admin, [
                ...$this->newUser(), 'tenant_id' => $this->tenantB->id, 'organization_wide_access' => true, 'is_active' => false,
            ], [$this->branches['A1']]);

            $this->assertSame($this->tenantA->id, $user->tenant_id);
            $this->assertFalse($user->fresh()->organization_wide_access);
            $this->assertTrue($user->fresh()->is_active);

            foreach ([['email' => 'NEW@a.test'], ['email' => 'other@a.test', 'password' => 'short'], ['email' => 'invalid']] as $change) {
                try {
                    $this->users->create($this->admin, [...$this->newUser(), ...$change]);
                    $this->fail('Invalid input was accepted.');
                } catch (ValidationException) {
                    $this->addToAssertionCount(1);
                }
            }

            foreach ([[], [$this->branches['A2']], [$this->branches['B1']]] as $branches) {
                $this->assertForbidden(fn () => $this->users->create($this->manager, ['name' => 'X', 'email' => 'x@a.test', 'password' => self::PASSWORD], $branches));
            }

            $this->assertForbidden(fn () => $this->users->update($this->admin, $user, ['branch_id' => $this->branches['B1']]));
        });
    }

    public function test_the_administrator_role_code_is_reserved(): void
    {
        $this->expectException(ValidationException::class);

        // Otherwise provisioning could later fill a role that the tenant controls.
        $admin = $this->admin;
        $this->asTenant($this->tenantA, fn () => $this->roles->create($admin, ['name' => 'X', 'code' => Role::ADMINISTRATOR]));
    }

    public function test_an_outdated_model_does_not_hide_a_change(): void
    {
        $this->asTenant($this->tenantA, function () {
            $outdated = User::find($this->worker->id);
            $outdated->forceFill(['is_active' => false])->syncOriginal();

            $this->users->deactivate($this->admin, $outdated);

            $this->assertFalse($this->worker->fresh()->is_active);
        });
    }

    public function test_actors_from_another_tenant_are_refused(): void
    {
        $adminB = $this->createAdministrator($this->tenantB, 'admin@b.test');

        $this->asTenant($this->tenantA, function () use ($adminB) {
            $this->assertForbidden(fn () => $this->users->update($adminB, $this->worker, ['name' => 'X']));
            $this->assertForbidden(fn () => $this->roles->create($adminB, ['name' => 'X', 'code' => 'x']));
        });

        $this->asTenant($this->tenantB, fn () => $this->assertForbidden(
            fn () => $this->users->update($adminB, $this->worker, ['name' => 'X']),
        ));
    }

    public function test_changes_are_logged_by_id_after_commit(): void
    {
        $this->securityLog->clear();

        $user = $this->asTenant($this->tenantA, function () {
            $user = $this->users->create($this->admin, $this->newUser(), [$this->branches['A1']]);
            $this->assignments->assignRole($this->admin, $user, $this->createRole('empty'));
            $this->assertSame([], $this->securityLog->getRecords(), 'Logged before the commit.');

            return $user;
        });

        $records = $this->securityLog->getRecords();
        $this->assertSame(['user.created', 'user.role_assigned'], array_map(fn ($record) => $record->message, $records));
        $this->assertSame($this->tenantA->id, $records[0]->context['tenant_id']);
        $this->assertSame($this->admin->id, $records[0]->context['actor_id']);
        $this->assertSame($user->id, $records[0]->context['user_id']);

        $text = json_encode($records);
        $this->assertStringNotContainsString('new@a.test', $text);
        $this->assertStringNotContainsString(self::PASSWORD, $text);
    }

    public function test_rolled_back_changes_are_not_logged(): void
    {
        $this->securityLog->clear();

        try {
            $this->asTenant($this->tenantA, function () {
                $this->users->deactivate($this->admin, $this->worker);

                throw new \RuntimeException;
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $this->securityLog->getRecords());
        $this->asTenant($this->tenantA, fn () => $this->assertTrue($this->worker->fresh()->is_active));
    }

    private function newUser(): array
    {
        return ['name' => 'New User', 'email' => 'new@a.test', 'password' => self::PASSWORD];
    }

    private function branch(string $code): Branch
    {
        return Branch::firstWhere('code', $code);
    }
}
