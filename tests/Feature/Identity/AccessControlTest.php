<?php

namespace Tests\Feature\Identity;

use App\Domain\Identity\Contracts\BranchScoped;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\PermissionCatalogue;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Tenancy\Models\Branch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** The authorization rules: permissions from roles, and branches independently of them. */
class AccessControlTest extends IdentityTestCase
{
    public function test_roles_combine_and_can_be_removed_separately(): void
    {
        $user = $this->createUser($this->tenantA, 'user@a.test');

        $this->asTenant($this->tenantA, function () use ($user) {
            $this->assertFalse($user->hasPermission('users.view'));

            $this->attachRole($user, $first = $this->createRole('first', ['users.view', 'roles.view']));
            $this->attachRole($user, $this->createRole('second', ['users.view', 'reports.view']));

            $this->assertSame(['reports.view', 'roles.view', 'users.view'], $this->access()->permissionCodes($user));

            $this->prepare(null, fn () => DB::table('user_roles')->where('role_id', $first->id)->delete());

            $this->assertSame(['reports.view', 'users.view'], $this->access()->permissionCodes($user));
        });
    }

    public function test_changes_apply_to_the_next_check_on_the_same_model(): void
    {
        $user = $this->createUser($this->tenantA, 'user@a.test', ['users.view'], ['A1']);

        $this->asTenant($this->tenantA, function () use ($user) {
            $this->assertTrue($user->hasPermission('users.view'));
            $role = $user->roles()->first();
            $setActive = fn (bool $active) => $this->prepare(null, fn () => Role::whereKey($role->id)->update(['is_active' => $active]));

            $setActive(false);
            $this->assertFalse($user->hasPermission('users.view'));

            $setActive(true);
            $this->assertTrue($user->hasPermission('users.view'));

            $this->prepare(null, fn () => DB::table('role_permissions')->where('role_id', $role->id)->delete());
            $this->assertFalse($user->hasPermission('users.view'));

            $this->assertTrue($user->hasBranchAccess($this->branches['A1']));
            $this->prepare(null, fn () => DB::table('user_branch_access')->where('user_id', $user->id)->delete());
            $this->assertFalse($user->hasBranchAccess($this->branches['A1']));
        });
    }

    public function test_branch_access_covers_assigned_branches_only(): void
    {
        $user = $this->createUser($this->tenantA, 'user@a.test', [], ['A1']);

        $this->asTenant($this->tenantA, function () use ($user) {
            $this->assertTrue($user->hasBranchAccess($this->branches['A1']));
            $this->assertFalse($user->hasBranchAccess($this->branches['A2']));
            $this->assertFalse($user->hasBranchAccess($this->branches['B1']));
            $this->assertFalse($user->hasBranchAccess((string) Str::uuid()));
            $this->assertFalse($user->hasBranchAccess('not-a-uuid'));
        });
    }

    public function test_no_branches_means_no_access_even_with_every_permission(): void
    {
        $everything = array_keys(PermissionCatalogue::PERMISSIONS);
        $user = $this->createUser($this->tenantA, 'user@a.test', $everything, [], ['branch_id' => $this->branches['A1']]);

        $this->asTenant($this->tenantA, function () use ($user) {
            $this->assertTrue($user->hasPermission('branches.view'));
            $this->assertFalse($user->hasOrganizationWideAccess());
            // The home branch grants nothing either.
            $this->assertFalse($user->hasBranchAccess($this->branches['A1']));
            $this->assertFalse(Gate::forUser($user)->allows('branches.view', Branch::firstWhere('code', 'A1')));
            $this->assertSame(0, $this->access()->limitToBranches(Branch::query(), $user, 'id')->count());
        });
    }

    public function test_organization_wide_access_is_explicit_and_stops_at_the_tenant(): void
    {
        $user = $this->createUser($this->tenantA, 'user@a.test', [], [], ['organization_wide_access' => true]);

        $this->asTenant($this->tenantA, function () use ($user) {
            $this->assertTrue($user->hasBranchAccess($this->branches['A1']));
            $this->assertTrue($user->hasBranchAccess($this->branches['A2']));
            $this->assertFalse($user->hasBranchAccess($this->branches['B1']));

            // It is reach, not permission.
            $this->assertFalse(Gate::forUser($user)->allows('branches.view', Branch::first()));

            // Read from the database, not from the model in memory.
            $this->prepare(null, fn () => User::whereKey($user->id)->update(['organization_wide_access' => false]));
            $this->assertTrue($user->organization_wide_access);
            $this->assertFalse($user->hasOrganizationWideAccess());
        });
    }

    public function test_inactive_users_hold_nothing(): void
    {
        $user = $this->createUser($this->tenantA, 'user@a.test', ['users.view'], ['A1'], ['organization_wide_access' => true]);

        $this->asTenant($this->tenantA, function () use ($user) {
            $this->prepare(null, fn () => User::whereKey($user->id)->update(['is_active' => false]));

            $this->assertHoldsNothing($user);
        });
    }

    public function test_users_hold_nothing_outside_their_own_tenant(): void
    {
        $this->assertHoldsNothing($this->admin);
        $this->asTenant($this->tenantB, fn () => $this->assertHoldsNothing($this->admin));
        $this->asTenant($this->tenantA, fn () => $this->assertTrue($this->admin->hasPermission('users.view')));
    }

    public function test_a_tenant_mismatch_is_refused_before_asking_the_database(): void
    {
        // Row-level security would refuse it too, so this proves the application's own check.
        $this->asTenant($this->tenantB, function () {
            DB::enableQueryLog();
            $this->assertHoldsNothing($this->admin);
            $this->assertSame([], DB::getQueryLog());
        });
    }

    public function test_a_record_needs_permission_and_branch(): void
    {
        $user = $this->createUser($this->tenantA, 'user@a.test', ['beneficiaries.view'], ['A1']);
        $record = fn (?string $branchId, ?string $tenantId = null) => new class($branchId, $tenantId ?? $this->tenantA->id) implements BranchScoped
        {
            public function __construct(private ?string $branch, private string $tenant) {}

            public function branchId(): ?string
            {
                return $this->branch;
            }

            public function tenantId(): string
            {
                return $this->tenant;
            }
        };

        $this->asTenant($this->tenantA, function () use ($user, $record) {
            $gate = Gate::forUser($user);

            $this->assertTrue($gate->allows('beneficiaries.view', $record($this->branches['A1'])));
            $this->assertFalse($gate->allows('beneficiaries.create', $record($this->branches['A1'])));
            $this->assertFalse($gate->allows('beneficiaries.view', $record($this->branches['A2'])));
            $this->assertFalse($gate->allows('beneficiaries.view', $record($this->branches['A1'], $this->tenantB->id)));

            // Organization-level records need organization-wide access.
            $this->assertFalse($gate->allows('beneficiaries.view', $record(null)));
            $this->assertTrue(Gate::forUser($this->admin)->allows('beneficiaries.view', $record(null)));

            // Unknown permissions and targets without a known branch are refused, even for administrators.
            $this->assertFalse(Gate::forUser($this->admin)->allows('beneficiaries.unknown'));
            $this->assertFalse(Gate::forUser($this->admin)->allows('beneficiaries.view', $this->branches['A1']));
            $this->assertFalse(Gate::forUser($this->admin)->allows('users.view', $user));
        });
    }

    public function test_lists_are_limited_to_reachable_branches(): void
    {
        $user = $this->createUser($this->tenantA, 'user@a.test', ['branches.view'], ['A1']);
        $codes = fn (User $user) => $this->access()->limitToBranches(Branch::orderBy('code'), $user, 'id')->pluck('code')->all();

        $this->asTenant($this->tenantA, function () use ($user, $codes) {
            $this->assertSame(['A1'], $codes($user));
            $this->assertSame(['A1', 'A2'], $codes($this->admin));

            $this->prepare(null, fn () => User::whereKey($user->id)->update(['is_active' => false]));
            $this->assertSame([], $codes($user));
        });
    }

    private function access(): AccessControl
    {
        return $this->app->make(AccessControl::class);
    }

    private function assertHoldsNothing(User $user): void
    {
        $this->assertFalse($user->hasPermission('users.view'));
        $this->assertSame([], $this->access()->permissionCodes($user));
        $this->assertFalse($user->hasOrganizationWideAccess());
        $this->assertFalse($user->hasBranchAccess($this->branches['A1']));
    }
}
