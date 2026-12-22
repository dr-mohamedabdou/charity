<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Follows the review of the social assessment tables. */
return new class extends Migration
{
    public function up(): void
    {
        // The name when it was decided; the type may be renamed later.
        DB::statement('ALTER TABLE eligibility_history ADD COLUMN assistance_type_name varchar(255)');

        // Row-level security also binds the owner, so existing rows are reached one tenant at
        // a time. They get the type's present name, the only one known.
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::select("select set_config('app.current_tenant_id', ?, true)", [$tenantId]);
            DB::update('UPDATE eligibility_history e SET assistance_type_name = t.name FROM assistance_types t WHERE t.tenant_id = e.tenant_id AND t.id = e.assistance_type_id');
        }
        DB::select("select set_config('app.current_tenant_id', '', true)");

        DB::unprepared(<<<'SQL'
            ALTER TABLE eligibility_history
                ALTER COLUMN assistance_type_name SET NOT NULL,
                ADD CONSTRAINT eligibility_history_number_check CHECK (decision_number >= 1);
            ALTER TABLE assessment_criterion_versions
                ADD CONSTRAINT assessment_criterion_versions_number_check CHECK (version >= 1);
            ALTER TABLE social_assessments
                ADD CONSTRAINT social_assessments_correction_check CHECK (corrects_assessment_id <> id);

            -- Temporary tables are looked up last, so that none can stand in for families or beneficiaries.
            ALTER FUNCTION set_subject_branch() SET search_path = public, pg_temp;

            CREATE INDEX social_assessments_researcher_index ON social_assessments (tenant_id, researcher_user_id);
            CREATE INDEX classification_assignments_classification_index ON beneficiary_classification_assignments (tenant_id, classification_id);
            CREATE INDEX eligibility_history_assistance_type_index ON eligibility_history (tenant_id, assistance_type_id);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX social_assessments_researcher_index, classification_assignments_classification_index, eligibility_history_assistance_type_index;
            ALTER FUNCTION set_subject_branch() RESET search_path;
            ALTER TABLE social_assessments DROP CONSTRAINT social_assessments_correction_check;
            ALTER TABLE assessment_criterion_versions DROP CONSTRAINT assessment_criterion_versions_number_check;
            ALTER TABLE eligibility_history DROP CONSTRAINT eligibility_history_number_check, DROP COLUMN assistance_type_name;
            SQL);
    }
};
