<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        Schema::create('assessment_criteria', function (Blueprint $table) {
            $this->tenantColumns($table);
            $table->string('code', 50);
            $table->string('applies_to', 20)->default('both');
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
        });

        // What a criterion asked and how it scored. Every change adds a version.
        Schema::create('assessment_criterion_versions', function (Blueprint $table) {
            $this->tenantColumns($table);
            $table->uuid('assessment_criterion_id');
            $table->integer('version');
            $table->string('name');
            $table->string('data_type', 20);
            $table->jsonb('options')->nullable();
            $table->boolean('is_required')->default(false);
            $table->decimal('weight', 5, 2)->nullable();
            $table->decimal('points_if_yes', 5, 2)->nullable();
            $table->decimal('points_if_no', 5, 2)->nullable();
            $table->timestampTz('created_at');

            $table->unique(['tenant_id', 'assessment_criterion_id', 'version'], 'assessment_criterion_versions_version_unique');
            $table->unique(['tenant_id', 'id', 'assessment_criterion_id', 'data_type'], 'assessment_criterion_versions_type_unique');
            $table->foreign(['tenant_id', 'assessment_criterion_id'])->references(['tenant_id', 'id'])->on('assessment_criteria')->restrictOnDelete();
        });

        Schema::create('social_assessments', function (Blueprint $table) {
            $this->tenantColumns($table);
            $this->subjectColumns($table);
            $table->uuid('researcher_user_id');
            $table->date('assessment_date');
            $table->string('status', 20)->default('draft');
            $table->text('observations')->nullable();
            $table->text('results')->nullable();
            $table->text('notes')->nullable();
            $table->decimal('total_score', 5, 2)->nullable();
            $table->uuid('corrects_assessment_id')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->uuid('completed_by_user_id')->nullable();
            $table->timestampsTz();

            // Targets for records that must concern the same subject.
            $table->unique(['tenant_id', 'id', 'family_id']);
            $table->unique(['tenant_id', 'id', 'beneficiary_id']);
            $table->index(['tenant_id', 'status', 'assessment_date']);
            $this->userForeign($table, 'researcher_user_id');
            $this->userForeign($table, 'completed_by_user_id');
        });
        Schema::table('social_assessments', fn (Blueprint $table) => $this->sameSubjectAssessment($table, 'corrects_assessment_id'));

        Schema::create('assessment_values', function (Blueprint $table) {
            $this->tenantColumns($table);
            $table->uuid('social_assessment_id');
            $table->uuid('assessment_criterion_id');
            $table->uuid('criterion_version_id');
            $table->string('data_type', 20);
            $table->text('value_text')->nullable();
            $table->decimal('value_number', 14, 2)->nullable();
            $table->boolean('value_boolean')->nullable();
            $table->string('value_option', 50)->nullable();
            $table->decimal('points', 5, 2)->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'social_assessment_id', 'assessment_criterion_id'], 'assessment_values_criterion_unique');
            $table->foreign(['tenant_id', 'social_assessment_id'])->references(['tenant_id', 'id'])->on('social_assessments')->restrictOnDelete();
            $table->foreign(['tenant_id', 'criterion_version_id', 'assessment_criterion_id', 'data_type'], 'assessment_values_version_foreign')
                ->references(['tenant_id', 'id', 'assessment_criterion_id', 'data_type'])->on('assessment_criterion_versions')->restrictOnDelete();
        });

        Schema::create('beneficiary_classifications', function (Blueprint $table) {
            $this->tenantColumns($table);
            $table->string('code', 50);
            $table->string('category', 100);
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'id', 'category']);
        });

        Schema::create('beneficiary_classification_assignments', function (Blueprint $table) {
            $this->tenantColumns($table);
            $this->subjectColumns($table);
            $table->uuid('classification_id');
            $table->string('category', 100);
            // The name when it was assigned; the definition may be renamed later.
            $table->string('classification_name');
            $table->text('reason');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->uuid('assigned_by_user_id');
            $table->uuid('ended_by_user_id')->nullable();
            $table->text('end_reason')->nullable();
            $table->timestampsTz();

            $table->foreign(['tenant_id', 'classification_id', 'category'], 'classification_assignments_classification_foreign')
                ->references(['tenant_id', 'id', 'category'])->on('beneficiary_classifications')->restrictOnDelete();
            $this->userForeign($table, 'assigned_by_user_id');
            $this->userForeign($table, 'ended_by_user_id');
        });

        // Only the list of support types. Requests and distribution come in Milestone 5.
        Schema::create('assistance_types', function (Blueprint $table) {
            $this->tenantColumns($table);
            $table->string('code', 50);
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('applies_to', 20)->default('both');
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('eligibility_history', function (Blueprint $table) {
            $this->tenantColumns($table);
            $this->subjectColumns($table);
            $table->uuid('assistance_type_id');
            // Counts the decisions for one subject and type; the highest is the latest.
            $table->integer('decision_number');
            $table->string('status', 20);
            $table->date('effective_from');
            $table->date('expires_at')->nullable();
            $table->date('decided_on');
            $table->text('rationale');
            $table->uuid('social_assessment_id')->nullable();
            $table->uuid('decided_by_user_id');
            $table->timestampTz('created_at');

            $table->foreign(['tenant_id', 'assistance_type_id'])->references(['tenant_id', 'id'])->on('assistance_types')->restrictOnDelete();
            $this->userForeign($table, 'decided_by_user_id');
            $this->sameSubjectAssessment($table, 'social_assessment_id');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE assessment_criteria
                ADD CONSTRAINT assessment_criteria_applies_to_check CHECK (applies_to IN ('family', 'individual', 'both'));

            ALTER TABLE assessment_criterion_versions
                ADD CONSTRAINT assessment_criterion_versions_type_check CHECK (data_type IN ('text', 'number', 'boolean', 'select')),
                ADD CONSTRAINT assessment_criterion_versions_options_check CHECK ((data_type = 'select') = (options IS NOT NULL)),
                ADD CONSTRAINT assessment_criterion_versions_points_check CHECK (
                    points_if_yes BETWEEN 0 AND 100 AND points_if_no BETWEEN 0 AND 100
                    AND (points_if_yes IS NOT NULL AND points_if_no IS NOT NULL) = (data_type = 'boolean' AND weight IS NOT NULL)
                    AND (points_if_yes IS NULL) = (points_if_no IS NULL)),
                -- A scored criterion is always answered, so that no total rests on a missing answer.
                ADD CONSTRAINT assessment_criterion_versions_weight_check CHECK (
                    weight IS NULL OR (weight > 0 AND is_required AND data_type IN ('boolean', 'select')));

            ALTER TABLE social_assessments
                ADD CONSTRAINT social_assessments_subject_check CHECK (num_nonnulls(family_id, beneficiary_id) = 1),
                ADD CONSTRAINT social_assessments_status_check CHECK (status IN ('draft', 'completed', 'cancelled')),
                ADD CONSTRAINT social_assessments_completion_check CHECK (
                    num_nonnulls(completed_at, completed_by_user_id) = CASE WHEN status = 'completed' THEN 2 ELSE 0 END),
                ADD CONSTRAINT social_assessments_score_check CHECK (
                    total_score IS NULL OR (status = 'completed' AND total_score BETWEEN 0 AND 100));
            CREATE UNIQUE INDEX uq_assessment_correction ON social_assessments (tenant_id, corrects_assessment_id)
                WHERE status <> 'cancelled';

            ALTER TABLE assessment_values
                ADD CONSTRAINT assessment_values_type_check CHECK (
                    (value_text IS NULL OR data_type = 'text') AND (value_number IS NULL OR data_type = 'number')
                    AND (value_boolean IS NULL OR data_type = 'boolean') AND (value_option IS NULL OR data_type = 'select')),
                ADD CONSTRAINT assessment_values_points_check CHECK (points BETWEEN 0 AND 100);

            ALTER TABLE beneficiary_classification_assignments
                ADD CONSTRAINT classification_assignments_subject_check CHECK (num_nonnulls(family_id, beneficiary_id) = 1),
                ADD CONSTRAINT classification_assignments_period_check CHECK (effective_to >= effective_from),
                ADD CONSTRAINT classification_assignments_ended_check CHECK ((effective_to IS NULL) = (ended_by_user_id IS NULL));
            CREATE UNIQUE INDEX uq_current_family_classification
                ON beneficiary_classification_assignments (tenant_id, family_id, category) WHERE effective_to IS NULL AND family_id IS NOT NULL;
            CREATE UNIQUE INDEX uq_current_beneficiary_classification
                ON beneficiary_classification_assignments (tenant_id, beneficiary_id, category) WHERE effective_to IS NULL AND beneficiary_id IS NOT NULL;

            ALTER TABLE assistance_types
                ADD CONSTRAINT assistance_types_applies_to_check CHECK (applies_to IN ('family', 'individual', 'both'));

            ALTER TABLE eligibility_history
                ADD CONSTRAINT eligibility_history_subject_check CHECK (num_nonnulls(family_id, beneficiary_id) = 1),
                ADD CONSTRAINT eligibility_history_status_check CHECK (status IN ('eligible', 'ineligible', 'suspended')),
                ADD CONSTRAINT eligibility_history_period_check CHECK (expires_at >= effective_from);
            CREATE UNIQUE INDEX uq_family_eligibility_decision
                ON eligibility_history (tenant_id, family_id, assistance_type_id, decision_number) WHERE family_id IS NOT NULL;
            CREATE UNIQUE INDEX uq_beneficiary_eligibility_decision
                ON eligibility_history (tenant_id, beneficiary_id, assistance_type_id, decision_number) WHERE beneficiary_id IS NOT NULL;

            -- The branch is always the subject's, whatever the application supplies. It records
            -- where the work was done and stays the same if the subject later moves.
            CREATE OR REPLACE FUNCTION set_subject_branch() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF num_nonnulls(NEW.family_id, NEW.beneficiary_id) <> 1 THEN
                    RAISE check_violation USING MESSAGE = 'Exactly one of family_id and beneficiary_id is required.';
                END IF;

                NEW.branch_id := CASE WHEN NEW.family_id IS NOT NULL
                    THEN (SELECT branch_id FROM families WHERE tenant_id = NEW.tenant_id AND id = NEW.family_id)
                    ELSE (SELECT branch_id FROM beneficiaries WHERE tenant_id = NEW.tenant_id AND id = NEW.beneficiary_id) END;

                IF NEW.branch_id IS NULL THEN
                    RAISE foreign_key_violation USING MESSAGE = 'The subject does not exist in this tenant.';
                END IF;

                RETURN NEW;
            END $$;

            -- An assessment follows its subject until it is completed or cancelled.
            CREATE TRIGGER social_assessments_branch BEFORE INSERT OR UPDATE ON social_assessments
                FOR EACH ROW EXECUTE FUNCTION set_subject_branch();
            CREATE TRIGGER classification_assignments_branch BEFORE INSERT ON beneficiary_classification_assignments
                FOR EACH ROW EXECUTE FUNCTION set_subject_branch();
            CREATE TRIGGER eligibility_history_branch BEFORE INSERT ON eligibility_history
                FOR EACH ROW EXECUTE FUNCTION set_subject_branch();
            SQL);

        $this->secureTenantTable('assessment_criteria', 'SELECT, INSERT, UPDATE (applies_to, is_active, updated_at)');
        $this->secureTenantTable('assessment_criterion_versions', 'SELECT, INSERT');
        $this->secureTenantTable('social_assessments', 'SELECT, INSERT, UPDATE (researcher_user_id, assessment_date, status,
            observations, results, notes, total_score, completed_at, completed_by_user_id, updated_at)');
        $this->secureTenantTable('assessment_values', 'SELECT, INSERT, UPDATE (value_text, value_number, value_boolean, value_option, points, updated_at)');
        $this->secureTenantTable('beneficiary_classifications', 'SELECT, INSERT, UPDATE (name, description, is_active, updated_at)');
        $this->secureTenantTable('beneficiary_classification_assignments', 'SELECT, INSERT, UPDATE (effective_to, ended_by_user_id, end_reason, updated_at)');
        $this->secureTenantTable('assistance_types', 'SELECT, INSERT, UPDATE (name, description, applies_to, is_active, updated_at)');
        $this->secureTenantTable('eligibility_history', 'SELECT, INSERT');

        $isDraft = "EXISTS (SELECT 1 FROM social_assessments a WHERE a.tenant_id = assessment_values.tenant_id
            AND a.id = assessment_values.social_assessment_id AND a.status = 'draft')";
        $role = $this->runtimeRole();

        DB::unprepared(<<<SQL
            -- Assessments start as drafts, and nothing about them changes once they are not.
            CREATE POLICY social_assessments_start_as_draft ON social_assessments AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK (status = 'draft');
            CREATE POLICY social_assessments_protect_history ON social_assessments AS RESTRICTIVE
                FOR UPDATE TO {$role} USING (status = 'draft') WITH CHECK (true);
            CREATE POLICY assessment_values_insert_into_draft ON assessment_values AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK ({$isDraft});
            CREATE POLICY assessment_values_protect_history ON assessment_values AS RESTRICTIVE
                FOR UPDATE TO {$role} USING ({$isDraft}) WITH CHECK (true);
            CREATE POLICY classification_assignments_protect_history ON beneficiary_classification_assignments AS RESTRICTIVE
                FOR UPDATE TO {$role} USING (effective_to IS NULL) WITH CHECK (true);
            SQL);
    }

    public function down(): void
    {
        foreach ([
            'eligibility_history', 'assistance_types', 'beneficiary_classification_assignments', 'beneficiary_classifications',
            'assessment_values', 'social_assessments', 'assessment_criterion_versions', 'assessment_criteria',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        DB::statement('DROP FUNCTION IF EXISTS set_subject_branch()');
    }

    private function tenantColumns(Blueprint $table): void
    {
        $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
        $table->foreignUuid('tenant_id')->constrained()->restrictOnDelete();
        $table->unique(['tenant_id', 'id']);
    }

    private function subjectColumns(Blueprint $table): void
    {
        $table->uuid('branch_id');
        $table->uuid('family_id')->nullable();
        $table->uuid('beneficiary_id')->nullable();

        $table->index(['tenant_id', 'family_id']);
        $table->index(['tenant_id', 'beneficiary_id']);

        foreach (['branch_id' => 'branches', 'family_id' => 'families', 'beneficiary_id' => 'beneficiaries'] as $column => $parent) {
            $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($parent)->restrictOnDelete();
        }
    }

    private function userForeign(Blueprint $table, string $column): void
    {
        $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
    }

    /** Whichever subject column is filled in, the linked assessment must have the same one. */
    private function sameSubjectAssessment(Blueprint $table, string $column): void
    {
        foreach (['family_id', 'beneficiary_id'] as $subject) {
            $table->foreign(['tenant_id', $column, $subject])->references(['tenant_id', 'id', $subject])->on('social_assessments')->restrictOnDelete();
        }
    }
};
