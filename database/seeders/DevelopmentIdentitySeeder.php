<?php

namespace Database\Seeders;

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\IdentityProvisioner;
use App\Domain\Identity\Services\SignIns;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantDatabaseContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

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
            'assistance_requests.view', 'assistance_requests.view_sensitive', 'assistance_requests.create', 'assistance_requests.submit',
            'assistance_requests.approve', 'assistance_allocations.manage', 'assistance_distributions.view', 'assistance_distributions.reverse',
            'financial_accounts.view', 'financial_transactions.reverse', 'reports.view',
        ]],
        'researcher' => ['Researcher', [
            'families.view', 'families.create', 'families.update', 'families.manage_members',
            'beneficiaries.view', 'beneficiaries.create', 'beneficiaries.update', 'beneficiaries.view_sensitive',
            'beneficiary_contacts.view', 'beneficiary_contacts.manage',
            'social_assessments.view', 'social_assessments.create', 'social_assessments.update', 'social_assessments.complete',
            'social_assessments.view_sensitive', 'classifications.view', 'classifications.assign', 'eligibility.view',
            'assistance_requests.view', 'assistance_requests.view_sensitive', 'assistance_requests.create', 'assistance_requests.submit',
        ]],
        'assistance-officer' => ['Assistance Officer', [
            'families.view', 'beneficiaries.view', 'beneficiary_contacts.view', 'classifications.view', 'eligibility.view',
            'assistance_requests.view', 'assistance_allocations.manage', 'assistance_distributions.view', 'assistance_distributions.record',
            'financial_accounts.view', 'financial_transactions.record_expense',
        ]],
        'accountant' => ['Accountant', [
            'financial_accounts.view', 'financial_accounts.view_balances', 'financial_accounts.manage', 'financial_accounts.oversee',
            'financial_categories.manage', 'financial_transactions.view', 'financial_transactions.view_sensitive', 'financial_transactions.record_income',
            'financial_transactions.record_expense', 'financial_transactions.post', 'financial_transactions.reverse', 'financial_transfers.record',
            'financial_periods.close', 'reports.view',
        ]],
        'read-only' => ['Read Only', ['branches.view', 'families.view', 'beneficiaries.view', 'assistance_requests.view', 'reports.view']],
    ];

    public function run(TenantDatabaseContext $database, IdentityProvisioner $provisioner, Tenant $tenant): void
    {
        $password = (string) config('identity.development_password');

        // As the owner's role, because nobody is signed in who could give access.
        $hasAdministrator = DB::usingConnection('pgsql_owner', fn () => $database->run($tenant->id, function () use ($password) {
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
        }));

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
        $user->forceFill(['branch_id' => $branch->id])->save();
        $user->roles()->attach($role, ['tenant_id' => $user->tenant_id]);
        $user->branches()->attach($branch, ['tenant_id' => $user->tenant_id]);
        app(SignIns::class)->setPassword($user, $password);
    }
}
