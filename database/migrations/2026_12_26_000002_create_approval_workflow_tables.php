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
            CREATE TABLE approval_workflows (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                -- Null for the organization's default workflow.
                assistance_type_id uuid,
                name varchar(255) NOT NULL,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz(0),
                updated_at timestamptz(0),
                UNIQUE (tenant_id, id),
                FOREIGN KEY (tenant_id, assistance_type_id) REFERENCES assistance_types (tenant_id, id) ON DELETE RESTRICT
            );
            CREATE UNIQUE INDEX uq_active_type_workflow ON approval_workflows (tenant_id, assistance_type_id)
                WHERE is_active AND assistance_type_id IS NOT NULL;
            CREATE UNIQUE INDEX uq_active_default_workflow ON approval_workflows (tenant_id)
                WHERE is_active AND assistance_type_id IS NULL;

            -- A draft until it is published, and fixed from then on.
            CREATE TABLE approval_workflow_versions (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                approval_workflow_id uuid NOT NULL,
                version integer NOT NULL CHECK (version >= 1),
                published_at timestamptz(0),
                published_by_user_id uuid,
                created_at timestamptz(0),
                updated_at timestamptz(0),
                UNIQUE (tenant_id, id),
                UNIQUE (tenant_id, approval_workflow_id, version),
                FOREIGN KEY (tenant_id, approval_workflow_id) REFERENCES approval_workflows (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, published_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT approval_workflow_versions_published_check CHECK ((published_at IS NULL) = (published_by_user_id IS NULL))
            );
            CREATE UNIQUE INDEX uq_draft_workflow_version ON approval_workflow_versions (tenant_id, approval_workflow_id)
                WHERE published_at IS NULL;

            CREATE TABLE approval_workflow_steps (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                workflow_version_id uuid NOT NULL,
                step_order integer NOT NULL CHECK (step_order >= 1),
                name varchar(255) NOT NULL,
                role_id uuid NOT NULL,
                created_at timestamptz(0) NOT NULL DEFAULT now(),
                UNIQUE (tenant_id, id, workflow_version_id),
                UNIQUE (tenant_id, workflow_version_id, step_order),
                FOREIGN KEY (tenant_id, workflow_version_id) REFERENCES approval_workflow_versions (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, role_id) REFERENCES roles (tenant_id, id) ON DELETE RESTRICT
            );
            CREATE INDEX approval_workflow_steps_role_index ON approval_workflow_steps (tenant_id, role_id);
            SQL);

        $this->secureTenantTable('approval_workflows', 'SELECT, INSERT, UPDATE (name, is_active, updated_at)');
        $this->secureTenantTable('approval_workflow_versions', 'SELECT, INSERT, UPDATE (published_at, published_by_user_id, updated_at)');
        $this->secureTenantTable('approval_workflow_steps', 'SELECT, INSERT, DELETE');

        $role = $this->runtimeRole();
        $isDraft = 'EXISTS (SELECT 1 FROM approval_workflow_versions v WHERE v.tenant_id = approval_workflow_steps.tenant_id
            AND v.id = approval_workflow_steps.workflow_version_id AND v.published_at IS NULL)';

        DB::unprepared(<<<SQL
            CREATE POLICY approval_workflow_versions_start_as_draft ON approval_workflow_versions AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK (published_at IS NULL);
            CREATE POLICY approval_workflow_versions_protect_published ON approval_workflow_versions AS RESTRICTIVE
                FOR UPDATE TO {$role} USING (published_at IS NULL) WITH CHECK (true);
            CREATE POLICY approval_workflow_steps_insert_into_draft ON approval_workflow_steps AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK ({$isDraft});
            CREATE POLICY approval_workflow_steps_delete_from_draft ON approval_workflow_steps AS RESTRICTIVE
                FOR DELETE TO {$role} USING ({$isDraft});
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE approval_workflow_steps; DROP TABLE approval_workflow_versions; DROP TABLE approval_workflows;');
    }
};
