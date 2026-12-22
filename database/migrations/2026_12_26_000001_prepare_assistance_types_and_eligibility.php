<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        $role = $this->runtimeRole();

        DB::unprepared(<<<SQL
            ALTER TABLE assistance_types
                ADD COLUMN requires_eligibility boolean NOT NULL DEFAULT true,
                -- The eligibility decision must rest on a completed assessment.
                ADD COLUMN requires_assessment boolean NOT NULL DEFAULT false,
                ADD CONSTRAINT assistance_types_requirements_check CHECK (requires_eligibility OR NOT requires_assessment);
            GRANT UPDATE (requires_eligibility, requires_assessment) ON assistance_types TO {$role};

            -- Lets a request point only to a decision about the same subject and type.
            ALTER TABLE eligibility_history
                ADD CONSTRAINT eligibility_history_family_type_unique UNIQUE (tenant_id, id, assistance_type_id, family_id),
                ADD CONSTRAINT eligibility_history_beneficiary_type_unique UNIQUE (tenant_id, id, assistance_type_id, beneficiary_id);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE eligibility_history
                DROP CONSTRAINT eligibility_history_beneficiary_type_unique,
                DROP CONSTRAINT eligibility_history_family_type_unique;
            ALTER TABLE assistance_types
                DROP CONSTRAINT assistance_types_requirements_check,
                DROP COLUMN requires_assessment,
                DROP COLUMN requires_eligibility;
            SQL);
    }
};
