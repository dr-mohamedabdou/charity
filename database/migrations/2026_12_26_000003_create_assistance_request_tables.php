<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE assistance_requests (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                branch_id uuid NOT NULL,
                family_id uuid,
                beneficiary_id uuid,
                assistance_type_id uuid NOT NULL,
                -- The name when the request was started; the type may be renamed later.
                assistance_type_name varchar(255) NOT NULL,
                -- Given on first submission.
                request_number integer CHECK (request_number >= 1),
                priority varchar(20) NOT NULL DEFAULT 'normal' CHECK (priority IN ('normal', 'urgent')),
                status varchar(20) NOT NULL DEFAULT 'draft',
                created_by_user_id uuid NOT NULL,
                -- About the last time it was closed; kept if a reversed delivery opens it again.
                closed_at timestamptz(0),
                closed_by_user_id uuid,
                close_reason text,
                created_at timestamptz(0),
                updated_at timestamptz(0),
                UNIQUE (tenant_id, id),
                UNIQUE (tenant_id, id, assistance_type_id),
                UNIQUE (tenant_id, id, family_id),
                UNIQUE (tenant_id, id, beneficiary_id),
                CONSTRAINT uq_assistance_request_number UNIQUE (tenant_id, request_number),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, family_id) REFERENCES families (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, beneficiary_id) REFERENCES beneficiaries (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, assistance_type_id) REFERENCES assistance_types (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, closed_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT assistance_requests_subject_check CHECK (num_nonnulls(family_id, beneficiary_id) = 1),
                CONSTRAINT assistance_requests_status_check CHECK (
                    status IN ('draft', 'in_review', 'returned', 'approved', 'rejected', 'withdrawn', 'completed', 'closed')),
                CONSTRAINT assistance_requests_number_check CHECK (
                    CASE status WHEN 'draft' THEN request_number IS NULL WHEN 'withdrawn' THEN true ELSE request_number IS NOT NULL END),
                CONSTRAINT assistance_requests_closed_check CHECK (
                    num_nonnulls(closed_at, closed_by_user_id, close_reason) IN (0, 3) AND (status <> 'closed' OR closed_at IS NOT NULL))
            );
            CREATE INDEX assistance_requests_status_index ON assistance_requests (tenant_id, status, created_at);
            CREATE INDEX assistance_requests_type_index ON assistance_requests (tenant_id, assistance_type_id);
            CREATE INDEX assistance_requests_family_index ON assistance_requests (tenant_id, family_id);
            CREATE INDEX assistance_requests_beneficiary_index ON assistance_requests (tenant_id, beneficiary_id);
            CREATE UNIQUE INDEX uq_undecided_family_request ON assistance_requests (tenant_id, family_id, assistance_type_id)
                WHERE family_id IS NOT NULL AND status IN ('draft', 'in_review', 'returned');
            CREATE UNIQUE INDEX uq_undecided_beneficiary_request ON assistance_requests (tenant_id, beneficiary_id, assistance_type_id)
                WHERE beneficiary_id IS NOT NULL AND status IN ('draft', 'in_review', 'returned');

            -- A draft follows its subject; from submission on, this is the branch where it was made.
            CREATE TRIGGER assistance_requests_branch BEFORE INSERT ON assistance_requests
                FOR EACH ROW EXECUTE FUNCTION set_subject_branch();
            CREATE TRIGGER assistance_requests_draft_branch BEFORE UPDATE ON assistance_requests
                FOR EACH ROW WHEN (OLD.status = 'draft') EXECUTE FUNCTION set_subject_branch();

            -- What was asked each time. Fixed once submitted; a returned request gets a new one.
            CREATE TABLE assistance_request_revisions (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                assistance_request_id uuid NOT NULL,
                -- Repeated from the request, to prove that the eligibility decision fits it.
                assistance_type_id uuid NOT NULL,
                family_id uuid,
                beneficiary_id uuid,
                revision_number integer NOT NULL CHECK (revision_number >= 1),
                reason text,
                notes text,
                eligibility_decision_id uuid,
                submitted_at timestamptz(0),
                submitted_by_user_id uuid,
                created_at timestamptz(0),
                updated_at timestamptz(0),
                UNIQUE (tenant_id, id),
                UNIQUE (tenant_id, id, assistance_request_id),
                UNIQUE (tenant_id, id, submitted_by_user_id),
                UNIQUE (tenant_id, assistance_request_id, revision_number),
                CONSTRAINT revisions_request_type_foreign FOREIGN KEY (tenant_id, assistance_request_id, assistance_type_id)
                    REFERENCES assistance_requests (tenant_id, id, assistance_type_id) ON DELETE RESTRICT,
                CONSTRAINT revisions_request_family_foreign FOREIGN KEY (tenant_id, assistance_request_id, family_id)
                    REFERENCES assistance_requests (tenant_id, id, family_id) ON DELETE RESTRICT,
                CONSTRAINT revisions_request_beneficiary_foreign FOREIGN KEY (tenant_id, assistance_request_id, beneficiary_id)
                    REFERENCES assistance_requests (tenant_id, id, beneficiary_id) ON DELETE RESTRICT,
                CONSTRAINT revisions_family_eligibility_foreign FOREIGN KEY (tenant_id, eligibility_decision_id, assistance_type_id, family_id)
                    REFERENCES eligibility_history (tenant_id, id, assistance_type_id, family_id) ON DELETE RESTRICT,
                CONSTRAINT revisions_beneficiary_eligibility_foreign FOREIGN KEY (tenant_id, eligibility_decision_id, assistance_type_id, beneficiary_id)
                    REFERENCES eligibility_history (tenant_id, id, assistance_type_id, beneficiary_id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, submitted_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT assistance_request_revisions_subject_check CHECK (num_nonnulls(family_id, beneficiary_id) = 1),
                CONSTRAINT assistance_request_revisions_submitted_check CHECK (
                    (submitted_at IS NULL) = (submitted_by_user_id IS NULL) AND (submitted_at IS NULL OR reason IS NOT NULL))
            );
            CREATE UNIQUE INDEX uq_open_request_revision ON assistance_request_revisions (tenant_id, assistance_request_id)
                WHERE submitted_at IS NULL;

            CREATE TABLE assistance_request_items (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                revision_id uuid NOT NULL,
                line_number integer NOT NULL CHECK (line_number >= 1),
                kind varchar(20) NOT NULL CHECK (kind IN ('money', 'in_kind')),
                description varchar(500),
                -- For money, the amount; the unit is then the currency.
                quantity numeric(14, 2) NOT NULL CHECK (quantity > 0),
                unit varchar(30) NOT NULL,
                estimated_value numeric(14, 2) CHECK (estimated_value >= 0),
                created_at timestamptz(0) NOT NULL DEFAULT now(),
                UNIQUE (tenant_id, id),
                UNIQUE (tenant_id, id, revision_id),
                UNIQUE (tenant_id, id, quantity),
                UNIQUE (tenant_id, revision_id, line_number),
                FOREIGN KEY (tenant_id, revision_id) REFERENCES assistance_request_revisions (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT assistance_request_items_fields_check CHECK (CASE kind
                    WHEN 'money' THEN unit ~ '^[A-Z]{3}$' AND estimated_value IS NULL ELSE description IS NOT NULL END)
            );

            -- One round of approval, for one revision, under one version of a workflow.
            CREATE TABLE approval_requests (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                assistance_request_id uuid NOT NULL,
                revision_id uuid NOT NULL,
                workflow_version_id uuid NOT NULL,
                current_step_id uuid,
                status varchar(20) NOT NULL DEFAULT 'in_progress',
                submitted_by_user_id uuid NOT NULL,
                finished_at timestamptz(0),
                created_at timestamptz(0),
                updated_at timestamptz(0),
                UNIQUE (tenant_id, id, revision_id),
                UNIQUE (tenant_id, id, workflow_version_id),
                UNIQUE (tenant_id, id, submitted_by_user_id),
                CONSTRAINT uq_revision_approval UNIQUE (tenant_id, revision_id),
                FOREIGN KEY (tenant_id, revision_id, assistance_request_id)
                    REFERENCES assistance_request_revisions (tenant_id, id, assistance_request_id) ON DELETE RESTRICT,
                CONSTRAINT approval_requests_submitter_foreign FOREIGN KEY (tenant_id, revision_id, submitted_by_user_id)
                    REFERENCES assistance_request_revisions (tenant_id, id, submitted_by_user_id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, workflow_version_id) REFERENCES approval_workflow_versions (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT approval_requests_step_foreign FOREIGN KEY (tenant_id, current_step_id, workflow_version_id)
                    REFERENCES approval_workflow_steps (tenant_id, id, workflow_version_id) ON DELETE RESTRICT,
                CONSTRAINT approval_requests_status_check CHECK (status IN ('in_progress', 'approved', 'rejected', 'returned', 'cancelled')),
                CONSTRAINT approval_requests_progress_check CHECK (
                    (status = 'in_progress') = (current_step_id IS NOT NULL) AND (status = 'in_progress') = (finished_at IS NULL))
            );
            CREATE UNIQUE INDEX uq_open_approval ON approval_requests (tenant_id, assistance_request_id) WHERE status = 'in_progress';
            CREATE INDEX approval_requests_queue_index ON approval_requests (tenant_id, current_step_id) WHERE status = 'in_progress';

            CREATE TABLE approval_actions (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                approval_request_id uuid NOT NULL,
                workflow_version_id uuid NOT NULL,
                step_id uuid NOT NULL,
                submitted_by_user_id uuid NOT NULL,
                actor_user_id uuid NOT NULL,
                action varchar(20) NOT NULL CHECK (action IN ('approve', 'reject', 'return')),
                comment text,
                created_at timestamptz(0) NOT NULL,
                UNIQUE (tenant_id, id),
                CONSTRAINT uq_one_decision_per_step UNIQUE (tenant_id, approval_request_id, step_id),
                CONSTRAINT uq_one_decision_per_person UNIQUE (tenant_id, approval_request_id, actor_user_id),
                FOREIGN KEY (tenant_id, approval_request_id, workflow_version_id)
                    REFERENCES approval_requests (tenant_id, id, workflow_version_id) ON DELETE RESTRICT,
                CONSTRAINT approval_actions_submitter_foreign FOREIGN KEY (tenant_id, approval_request_id, submitted_by_user_id)
                    REFERENCES approval_requests (tenant_id, id, submitted_by_user_id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, step_id, workflow_version_id)
                    REFERENCES approval_workflow_steps (tenant_id, id, workflow_version_id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, actor_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT approval_actions_not_own_request_check CHECK (actor_user_id <> submitted_by_user_id),
                CONSTRAINT approval_actions_comment_check CHECK (action = 'approve' OR comment IS NOT NULL)
            );

            -- Quantities an approver lowered. The last one for an item counts.
            CREATE TABLE approval_action_items (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                approval_action_id uuid NOT NULL,
                request_item_id uuid NOT NULL,
                previous_quantity numeric(14, 2) NOT NULL,
                quantity numeric(14, 2) NOT NULL CHECK (quantity >= 0),
                created_at timestamptz(0) NOT NULL DEFAULT now(),
                UNIQUE (tenant_id, approval_action_id, request_item_id),
                FOREIGN KEY (tenant_id, approval_action_id) REFERENCES approval_actions (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, request_item_id) REFERENCES assistance_request_items (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT approval_action_items_lowered_check CHECK (quantity < previous_quantity)
            );

            -- The outcome of the approved round.
            CREATE TABLE assistance_approved_items (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                assistance_request_id uuid NOT NULL,
                revision_id uuid NOT NULL,
                approval_request_id uuid NOT NULL,
                request_item_id uuid NOT NULL,
                requested_quantity numeric(14, 2) NOT NULL,
                approved_quantity numeric(14, 2) NOT NULL,
                -- Kept by triggers on assistance_allocations; the application cannot write it.
                allocated_quantity numeric(14, 2) NOT NULL DEFAULT 0,
                created_at timestamptz(0) NOT NULL DEFAULT now(),
                UNIQUE (tenant_id, id, assistance_request_id),
                CONSTRAINT uq_approved_request_item UNIQUE (tenant_id, request_item_id),
                FOREIGN KEY (tenant_id, revision_id, assistance_request_id)
                    REFERENCES assistance_request_revisions (tenant_id, id, assistance_request_id) ON DELETE RESTRICT,
                CONSTRAINT approved_items_approval_foreign FOREIGN KEY (tenant_id, approval_request_id, revision_id)
                    REFERENCES approval_requests (tenant_id, id, revision_id) ON DELETE RESTRICT,
                CONSTRAINT approved_items_item_foreign FOREIGN KEY (tenant_id, request_item_id, revision_id)
                    REFERENCES assistance_request_items (tenant_id, id, revision_id) ON DELETE RESTRICT,
                CONSTRAINT approved_items_requested_foreign FOREIGN KEY (tenant_id, request_item_id, requested_quantity)
                    REFERENCES assistance_request_items (tenant_id, id, quantity) ON DELETE RESTRICT,
                CONSTRAINT assistance_approved_items_quantity_check CHECK (
                    approved_quantity BETWEEN 0 AND requested_quantity AND allocated_quantity BETWEEN 0 AND approved_quantity)
            );
            CREATE INDEX assistance_approved_items_request_index ON assistance_approved_items (tenant_id, assistance_request_id);
            SQL);

        $this->secureTenantTable('assistance_requests', 'SELECT, INSERT, UPDATE (request_number, priority, status,
            closed_at, closed_by_user_id, close_reason, updated_at)');
        $this->secureTenantTable('assistance_request_revisions', 'SELECT, INSERT, UPDATE (reason, notes, eligibility_decision_id,
            submitted_at, submitted_by_user_id, updated_at)');
        $this->secureTenantTable('assistance_request_items', 'SELECT, INSERT, DELETE');
        $this->secureTenantTable('approval_requests', 'SELECT, INSERT, UPDATE (current_step_id, status, finished_at, updated_at)');
        $this->secureTenantTable('approval_actions', 'SELECT, INSERT');
        $this->secureTenantTable('approval_action_items', 'SELECT, INSERT');
        $this->secureTenantTable('assistance_approved_items', 'SELECT, INSERT (id, tenant_id, assistance_request_id, revision_id,
            approval_request_id, request_item_id, requested_quantity, approved_quantity)');

        $role = $this->runtimeRole();
        $isOpen = 'EXISTS (SELECT 1 FROM assistance_request_revisions r WHERE r.tenant_id = assistance_request_items.tenant_id
            AND r.id = assistance_request_items.revision_id AND r.submitted_at IS NULL)';

        DB::unprepared(<<<SQL
            CREATE POLICY assistance_requests_start_as_draft ON assistance_requests AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK (status = 'draft');
            CREATE POLICY assistance_requests_protect_history ON assistance_requests AS RESTRICTIVE
                FOR UPDATE TO {$role} USING (status NOT IN ('rejected', 'withdrawn')) WITH CHECK (true);

            CREATE POLICY assistance_request_revisions_start_open ON assistance_request_revisions AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK (submitted_at IS NULL);
            CREATE POLICY assistance_request_revisions_protect_history ON assistance_request_revisions AS RESTRICTIVE
                FOR UPDATE TO {$role} USING (submitted_at IS NULL) WITH CHECK (true);
            CREATE POLICY assistance_request_items_insert_into_open ON assistance_request_items AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK ({$isOpen});
            CREATE POLICY assistance_request_items_delete_from_open ON assistance_request_items AS RESTRICTIVE
                FOR DELETE TO {$role} USING ({$isOpen});

            CREATE POLICY approval_requests_start_in_progress ON approval_requests AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK (status = 'in_progress' AND EXISTS (SELECT 1 FROM approval_workflow_versions v
                    WHERE v.tenant_id = approval_requests.tenant_id AND v.id = approval_requests.workflow_version_id AND v.published_at IS NOT NULL));
            CREATE POLICY approval_requests_protect_history ON approval_requests AS RESTRICTIVE
                FOR UPDATE TO {$role} USING (status = 'in_progress') WITH CHECK (true);
            -- Decisions are taken in order, one step at a time.
            CREATE POLICY approval_actions_only_current_step ON approval_actions AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK (EXISTS (SELECT 1 FROM approval_requests a WHERE a.tenant_id = approval_actions.tenant_id
                    AND a.id = approval_actions.approval_request_id AND a.current_step_id = approval_actions.step_id));
            CREATE POLICY assistance_approved_items_need_approval ON assistance_approved_items AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK (EXISTS (SELECT 1 FROM approval_requests a WHERE a.tenant_id = assistance_approved_items.tenant_id
                    AND a.id = assistance_approved_items.approval_request_id AND a.status = 'approved'));
            SQL);
    }

    public function down(): void
    {
        $this->ensureUnused();

        foreach ([
            'assistance_approved_items', 'approval_action_items', 'approval_actions', 'approval_requests',
            'assistance_request_items', 'assistance_request_revisions', 'assistance_requests',
        ] as $table) {
            DB::statement("DROP TABLE {$table}");
        }
    }

    /** Later migrations look first, but each is rolled back on its own, and a request may be started in between. */
    private function ensureUnused(): void
    {
        DB::statement('LOCK TABLE assistance_requests IN SHARE MODE');

        // Row-level security also binds the owner, so tenants are looked at one at a time.
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::select("select set_config('app.current_tenant_id', ?, true)", [$tenantId]);

            if (DB::table('assistance_requests')->exists()) {
                throw new RuntimeException('There are already assistance requests. Rolling this back would delete them.');
            }
        }

        DB::select("select set_config('app.current_tenant_id', '', true)");
    }
};
