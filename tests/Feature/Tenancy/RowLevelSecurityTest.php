<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Tenancy\Exceptions\TenantContextViolation;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Required tests 6 and 7. Everything here uses plain queries as the runtime role,
 * so only PostgreSQL can be doing the isolating.
 */
class RowLevelSecurityTest extends TenancyTestCase
{
    /** Raised both for missing privileges and for rows refused by a policy. */
    private const INSUFFICIENT_PRIVILEGE = '42501';

    public function test_runtime_role_cannot_bypass_row_level_security(): void
    {
        $role = DB::selectOne('select rolname, rolsuper, rolbypassrls, rolcreaterole from pg_roles where rolname = current_user');

        $this->assertSame(config('database.connections.pgsql.username'), $role->rolname);
        $this->assertFalse($role->rolsuper);
        $this->assertFalse($role->rolbypassrls);
        $this->assertFalse($role->rolcreaterole);
        $this->assertSame(0, DB::table('pg_auth_members')->whereRaw('member = current_user::regrole')->count());

        $tables = DB::select(<<<'SQL'
            select relname, relrowsecurity, relforcerowsecurity, pg_get_userbyid(relowner) = current_user as owned
            from pg_class where relkind = 'r' and relnamespace = 'public'::regnamespace and relname <> 'migrations'
            order by relname
            SQL);

        $this->assertSame([
            'access_changes', 'approval_action_items', 'approval_actions', 'approval_requests', 'approval_workflow_steps',
            'approval_workflow_versions', 'approval_workflows', 'assessment_criteria',
            'assessment_criterion_versions', 'assessment_values', 'assistance_allocation_releases', 'assistance_allocations',
            'assistance_approved_items', 'assistance_distribution_items', 'assistance_distributions',
            'assistance_request_closures', 'assistance_request_editors', 'assistance_request_items', 'assistance_request_revisions', 'assistance_requests', 'assistance_types',
            'beneficiaries', 'beneficiary_classification_assignments', 'beneficiary_classifications',
            'beneficiary_contacts', 'branches', 'document_erasures', 'document_events', 'document_keeping_steps', 'document_scans', 'documents', 'eligibility_history', 'families', 'family_members',
            'financial_account_assignments', 'financial_account_events', 'financial_accounts', 'financial_categories', 'financial_closings', 'financial_document_decisions', 'financial_document_holds', 'financial_document_periods', 'financial_document_rules', 'financial_evidence_checks', 'financial_setups', 'financial_transaction_documents', 'financial_transactions', 'permissions',
            'role_permissions', 'roles', 'social_assessments', 'tenant_settings', 'tenants', 'user_branch_access',
            'user_passwords', 'user_roles', 'user_sign_ins', 'users',
        ], array_column($tables, 'relname'));

        foreach ($tables as $table) {
            $this->assertFalse($table->owned, $table->relname);

            // The platform catalogue has no tenant data; the runtime role may only read it.
            if ($table->relname === 'permissions') {
                continue;
            }

            $this->assertTrue($table->relrowsecurity, $table->relname);
            // tenants is deliberately not forced; see the isolation migration.
            $this->assertSame($table->relname !== 'tenants', $table->relforcerowsecurity, $table->relname);
        }
    }

    public function test_each_tenant_reads_only_its_own_rows(): void
    {
        $this->assertSame(['A1', 'A2'], $this->branchCodesOf($this->tenantA));
        $this->assertSame(['B1'], $this->branchCodesOf($this->tenantB));

        foreach ([$this->tenantA, $this->tenantB] as $tenant) {
            $this->withDatabaseTenant($tenant, function () use ($tenant) {
                $this->assertSame([$tenant->id], DB::table('tenant_settings')->pluck('tenant_id')->all());
                $this->assertSame([$tenant->id], DB::table('tenants')->pluck('id')->all());
            });
        }
    }

    public function test_a_tenant_cannot_change_another_tenants_rows(): void
    {
        $pairs = [
            [$this->tenantA, $this->tenantB, $this->branches['B1']],
            [$this->tenantB, $this->tenantA, $this->branches['A1']],
        ];

        foreach ($pairs as [$attacker, $victim, $branchId]) {
            $this->withDatabaseTenant($attacker, function () use ($victim, $branchId) {
                $this->assertSame(0, DB::table('branches')->where('id', $branchId)->update(['name' => 'Changed']));
                $this->assertSame(0, DB::table('branches')->where('id', $branchId)->delete());
                $this->assertSame(0, DB::table('tenant_settings')->where('tenant_id', $victim->id)->update(['setting_value' => '{}']));
                $this->assertSame(0, DB::table('tenant_settings')->where('tenant_id', $victim->id)->delete());
            });

            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant(
                $attacker,
                fn () => DB::table('branches')->insert(['tenant_id' => $victim->id, 'code' => 'X', 'name' => 'X']),
            ));

            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant(
                $attacker,
                fn () => DB::table('tenant_settings')->insert(['tenant_id' => $victim->id, 'setting_key' => 'x', 'setting_value' => '{}']),
            ));

            // Handing over an own row is also refused.
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant(
                $attacker,
                fn () => DB::table('branches')->update(['tenant_id' => $victim->id]),
            ));
        }

        $this->assertSame(['A1', 'A2'], $this->branchCodesOf($this->tenantA));
        $this->assertSame(['B1'], $this->branchCodesOf($this->tenantB));
    }

    public function test_a_tenant_can_change_its_own_rows(): void
    {
        $this->withDatabaseTenant($this->tenantA, function () {
            $this->assertSame(1, DB::table('branches')->where('code', 'A1')->update(['name' => 'Renamed']));
            $this->assertSame(1, DB::table('branches')->where('code', 'A2')->delete());
        });

        $this->assertSame(['A1'], $this->branchCodesOf($this->tenantA));
    }

    public function test_nothing_is_visible_or_writable_without_a_tenant(): void
    {
        // Outside a transaction, inside one, and with the empty value left behind by an earlier one.
        $this->assertNoTenantContext();

        $this->withDatabaseTenant(null, function () {
            foreach (['tenants', 'branches', 'tenant_settings'] as $table) {
                $this->assertSame(0, DB::table($table)->count(), $table);
            }

            $this->assertSame(0, DB::table('branches')->update(['name' => 'Changed']));
            $this->assertSame(0, DB::table('branches')->delete());
        });

        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => DB::table('branches')
            ->insert(['tenant_id' => $this->tenantA->id, 'code' => 'X', 'name' => 'X']));
    }

    public function test_a_malformed_tenant_id_raises_an_error(): void
    {
        $this->assertSqlState('22P02', fn () => DB::transaction(function () {
            DB::select("select set_config('app.current_tenant_id', 'not-a-uuid', true)");
            DB::table('branches')->count();
        }));
    }

    public function test_models_are_closed_without_a_tenant(): void
    {
        $this->assertSame(0, Branch::count());
        $this->assertStringContainsString('1 = 0', Branch::query()->toSql());

        $this->expectException(TenantContextViolation::class);
        Branch::create(['code' => 'X', 'name' => 'X']);
    }

    public function test_removing_the_model_scope_does_not_expose_other_tenants(): void
    {
        $codes = $this->asTenant($this->tenantA, fn () => Branch::withoutGlobalScopes()->orderBy('code')->pluck('code')->all());

        $this->assertSame(['A1', 'A2'], $codes);
    }

    public function test_the_model_scope_filters_by_itself(): void
    {
        $sql = $this->asTenant($this->tenantA, fn () => Branch::query()->toRawSql());

        $this->assertStringContainsString("\"branches\".\"tenant_id\" = '{$this->tenantA->id}'", $sql);
    }

    public function test_runtime_role_cannot_change_tenants_or_the_schema(): void
    {
        $statements = [
            "insert into tenants (name, slug) values ('X', 'x')",
            "update tenants set status = 'active'",
            'delete from tenants',
            'truncate branches',
            'alter table branches disable row level security',
            'drop policy branches_tenant_isolation on branches',
            'create table public.intruder (id int)',
            'set role charity_owner',
        ];

        foreach ($statements as $statement) {
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant(
                $this->tenantA,
                fn () => DB::statement($statement),
            ));
        }
    }

    public function test_tenant_lookup_reveals_only_the_id_and_status_of_one_exact_slug(): void
    {
        $lookup = fn (string $slug) => DB::select('select * from public.resolve_tenant_by_slug(?)', [$slug]);

        $this->assertEquals([(object) ['id' => $this->tenantA->id, 'status' => 'active']], $lookup('charity-a'));

        foreach (['', '%', 'charity-%', "' or true --"] as $guess) {
            $this->assertSame([], $lookup($guess));
        }

        $this->assertNull(Tenant::first());
        $this->assertFalse($this->owner()->scalar(<<<'SQL'
            select exists (
                select from pg_proc, aclexplode(proacl) as acl
                where proname = 'resolve_tenant_by_slug' and acl.grantee = 0
            )
            SQL));
    }
}
