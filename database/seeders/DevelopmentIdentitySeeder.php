<?php

namespace Database\Seeders;

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\IdentityProvisioner;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantDatabaseContext;
use Illuminate\Database\Seeder;

/** Suggested roles and fictional users for one sample tenant. Called by DatabaseSeeder only. */
class DevelopmentIdentitySeeder extends Seeder
{
    /** @var array<string, array{string, list<string>}> Name and permissions by role code. */
    private const ROLES = [
        'branch-manager' => ['Branch Manager', [
            'users.view', 'users.create', 'users.update', 'roles.view', 'roles.assign', 'branches.view', 'branches.assign',
            'families.view', 'families.create', 'families.update', 'families.archive', 'families.manage_members',
            'beneficiaries.view', 'beneficiaries.create', 'beneficiaries.update', 'beneficiaries.archive', 'beneficiaries.view_sensitive',
            'beneficiary_contacts.view', 'beneficiary_contacts.manage',
            'social_assessments.view', 'social_assessments.create', 'social_assessments.update', 'social_assessments.complete',
            'social_assessments.view_sensitive', 'classifications.view', 'classifications.assign', 'eligibility.view', 'eligibility.record',
            'assistance.view', 'assistance.approve', 'reports.view',
        ]],
        'researcher' => ['Researcher', [
            'families.view', 'families.create', 'families.update', 'families.manage_members',
            'beneficiaries.view', 'beneficiaries.create', 'beneficiaries.update', 'beneficiaries.view_sensitive',
            'beneficiary_contacts.view', 'beneficiary_contacts.manage',
            'social_assessments.view', 'social_assessments.create', 'social_assessments.update', 'social_assessments.complete',
            'social_assessments.view_sensitive', 'classifications.view', 'classifications.assign', 'eligibility.view',
        ]],
        'assistance-officer' => ['Assistance Officer', [
            'families.view', 'beneficiaries.view', 'beneficiary_contacts.view', 'classifications.view', 'eligibility.view', 'assistance.view',
        ]],
        'accountant' => ['Accountant', ['finance.view', 'finance.manage', 'reports.view']],
        'read-only' => ['Read Only', ['branches.view', 'families.view', 'beneficiaries.view', 'assistance.view', 'reports.view']],
    ];

    public function run(TenantDatabaseContext $database, IdentityProvisioner $provisioner, Tenant $tenant): void
    {
        $password = (string) config('identity.development_password');

        $hasAdministrator = $database->run($tenant->id, function () use ($password) {
            foreach (self::ROLES as $code => [$name, $permissions]) {
                $role = Role::firstOrCreate(['code' => $code], ['name' => $name]);

                // Later changes made to a sample role are left alone.
                if ($role->wasRecentlyCreated) {
                    $role->permissions()->attach(
                        Permission::whereIn('code', $permissions)->pluck('id'),
                        ['tenant_id' => $role->tenant_id],
                    );
                }

                if ($password !== '') {
                    $this->createUser("{$code}@example.test", $name, $password, $role);
                }
            }

            return User::where('email', 'administrator@example.test')->exists();
        });

        if ($password !== '' && ! $hasAdministrator) {
            $provisioner->createAdministrator($tenant, 'Sample Administrator', 'administrator@example.test', $password);
        }
    }

    private function createUser(string $email, string $name, string $password, Role $role): void
    {
        if (User::where('email', $email)->exists()) {
            return;
        }

        $branch = Branch::firstWhere('code', 'MAIN');

        $user = new User(['name' => "Sample {$name}", 'email' => $email]);
        $user->forceFill(['password' => $password, 'branch_id' => $branch->id])->save();
        $user->roles()->attach($role, ['tenant_id' => $user->tenant_id]);
        $user->branches()->attach($branch, ['tenant_id' => $user->tenant_id]);
    }
}
