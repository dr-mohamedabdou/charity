<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Whoever wrote, edited or submitted a request cannot decide on it. */
return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        $role = $this->runtimeRole();

        DB::unprepared(<<<'SQL'
            -- Everyone who edited a request after it was started, once each.
            CREATE TABLE assistance_request_editors (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                assistance_request_id uuid NOT NULL,
                user_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT uq_request_editor UNIQUE (tenant_id, assistance_request_id, user_id),
                FOREIGN KEY (tenant_id, assistance_request_id) REFERENCES assistance_requests (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT
            );
            SQL);

        $this->secureTenantTable('assistance_request_editors', 'SELECT, INSERT (id, tenant_id, assistance_request_id, user_id)');

        DB::unprepared(<<<SQL
            CREATE POLICY approval_actions_not_by_author ON approval_actions AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK (EXISTS (SELECT 1 FROM approval_requests a
                    JOIN assistance_requests r ON r.tenant_id = a.tenant_id AND r.id = a.assistance_request_id
                    WHERE a.tenant_id = approval_actions.tenant_id AND a.id = approval_actions.approval_request_id
                        AND r.created_by_user_id <> approval_actions.actor_user_id
                        AND NOT EXISTS (SELECT 1 FROM assistance_request_editors e WHERE e.tenant_id = r.tenant_id
                            AND e.assistance_request_id = r.id AND e.user_id = approval_actions.actor_user_id)
                        AND NOT EXISTS (SELECT 1 FROM assistance_request_revisions v WHERE v.tenant_id = r.tenant_id
                            AND v.assistance_request_id = r.id AND v.submitted_by_user_id = approval_actions.actor_user_id)));
            SQL);
    }

    public function down(): void
    {
        $this->ensureUnused();

        DB::unprepared(<<<'SQL'
            DROP POLICY approval_actions_not_by_author ON approval_actions;
            DROP TABLE assistance_request_editors;
            SQL);
    }

    /** Who edited a request is recorded nowhere else in the database; without it, editors could approve. */
    private function ensureUnused(): void
    {
        // Until this migration is rolled back, so that none is started after looking.
        DB::statement('LOCK TABLE assistance_requests IN SHARE MODE');

        // Row-level security also binds the owner, so tenants are looked at one at a time.
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::select("select set_config('app.current_tenant_id', ?, true)", [$tenantId]);

            if (DB::table('assistance_requests')->exists()) {
                throw new RuntimeException('There are already assistance requests. Rolling this back would delete the record of who edited them.');
            }
        }

        DB::select("select set_config('app.current_tenant_id', '', true)");
    }
};
