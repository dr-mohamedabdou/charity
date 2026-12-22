<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A family and its active members always belong to the same branch. */
return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        DB::statement('ALTER TABLE family_members ADD COLUMN branch_id uuid');

        // Row-level security also binds the owner, so existing rows are reached one tenant
        // at a time. Ended memberships get the family's present branch, the only one known.
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::select("select set_config('app.current_tenant_id', ?, true)", [$tenantId]);
            DB::update('UPDATE family_members m SET branch_id = f.branch_id FROM families f WHERE f.tenant_id = m.tenant_id AND f.id = m.family_id');
        }
        DB::select("select set_config('app.current_tenant_id', '', true)");

        DB::unprepared(<<<SQL
            ALTER TABLE families ADD CONSTRAINT families_tenant_branch_id_unique UNIQUE (tenant_id, branch_id, id);
            ALTER TABLE beneficiaries ADD CONSTRAINT beneficiaries_tenant_branch_id_unique UNIQUE (tenant_id, branch_id, id);

            -- Empty once the membership ends, which releases it from the two rules below:
            -- history keeps its branch while the family or the person moves on.
            ALTER TABLE family_members
                ALTER COLUMN branch_id SET NOT NULL,
                ADD COLUMN active_branch_id uuid GENERATED ALWAYS AS (CASE WHEN ended_at IS NULL THEN branch_id END) STORED;

            -- Deferrable, so that one transaction can move a family and its members together.
            ALTER TABLE family_members
                ADD CONSTRAINT family_members_branch_foreign FOREIGN KEY (tenant_id, branch_id)
                    REFERENCES branches (tenant_id, id) ON DELETE RESTRICT,
                ADD CONSTRAINT family_members_active_family_branch_foreign FOREIGN KEY (tenant_id, active_branch_id, family_id)
                    REFERENCES families (tenant_id, branch_id, id) DEFERRABLE INITIALLY IMMEDIATE,
                ADD CONSTRAINT family_members_active_beneficiary_branch_foreign FOREIGN KEY (tenant_id, active_branch_id, beneficiary_id)
                    REFERENCES beneficiaries (tenant_id, branch_id, id) DEFERRABLE INITIALLY IMMEDIATE;

            GRANT UPDATE (branch_id) ON family_members TO {$this->runtimeRole()};
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE family_members DROP COLUMN active_branch_id, DROP COLUMN branch_id;
            ALTER TABLE families DROP CONSTRAINT families_tenant_branch_id_unique;
            ALTER TABLE beneficiaries DROP CONSTRAINT beneficiaries_tenant_branch_id_unique;
            SQL);
    }
};
