<?php

use App\Domain\Assistance\Database\KeepsAssistanceRequests;
use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Changes from the review of Milestone 5, made before it was in use. */
return new class extends Migration
{
    use KeepsAssistanceRequests, SecuresTenantTables;

    public function up(): void
    {
        $this->ensureUnused();
        $role = $this->runtimeRole();

        DB::unprepared(<<<SQL
            -- Every release and every closing is a record of its own, so that none replaces another.
            CREATE TABLE assistance_allocation_releases (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                assistance_request_id uuid NOT NULL,
                allocation_id uuid NOT NULL,
                quantity numeric(14, 2) NOT NULL CHECK (quantity > 0),
                reason text NOT NULL,
                released_by_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY (tenant_id, allocation_id, assistance_request_id)
                    REFERENCES assistance_allocations (tenant_id, id, assistance_request_id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, released_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT
            );
            CREATE INDEX assistance_allocation_releases_allocation_index ON assistance_allocation_releases (tenant_id, allocation_id);

            CREATE TABLE assistance_request_closures (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                assistance_request_id uuid NOT NULL,
                reason text NOT NULL,
                closed_by_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY (tenant_id, assistance_request_id) REFERENCES assistance_requests (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, closed_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT
            );
            CREATE INDEX assistance_request_closures_request_index ON assistance_request_closures (tenant_id, assistance_request_id);

            REVOKE UPDATE (released_quantity) ON assistance_allocations FROM {$role};
            ALTER TABLE assistance_allocations
                DROP CONSTRAINT assistance_allocations_released_check,
                DROP COLUMN released_at, DROP COLUMN released_by_user_id, DROP COLUMN release_reason;
            ALTER TABLE assistance_requests
                DROP CONSTRAINT assistance_requests_closed_check,
                DROP COLUMN closed_at, DROP COLUMN closed_by_user_id, DROP COLUMN close_reason;

            -- The value of one unit, not of the whole line.
            ALTER TABLE assistance_request_items RENAME COLUMN estimated_value TO estimated_unit_value;

            -- A delivery is of money or in kind, never both, and by a method that suits it.
            ALTER TABLE assistance_distributions
                ADD COLUMN kind varchar(20) NOT NULL,
                ADD CONSTRAINT assistance_distributions_kind_check CHECK (CASE kind
                    WHEN 'money' THEN delivery_method IN ('cash', 'bank_transfer', 'e_wallet', 'voucher', 'other')
                    WHEN 'in_kind' THEN delivery_method IN ('voucher', 'collection', 'home_delivery', 'other')
                    ELSE false END);
            GRANT INSERT (kind) ON assistance_distributions TO {$role};
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION count_released_assistance() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            BEGIN
                -- This in turn lowers the allocated total of the approved item.
                UPDATE assistance_allocations SET released_quantity = released_quantity + NEW.quantity
                    WHERE tenant_id = NEW.tenant_id AND id = NEW.allocation_id;

                IF NOT FOUND THEN
                    RAISE foreign_key_violation USING MESSAGE = 'The allocation does not exist in this tenant.';
                END IF;

                RETURN NULL;
            END $$;
            CREATE TRIGGER assistance_allocation_releases_count AFTER INSERT ON assistance_allocation_releases
                FOR EACH ROW EXECUTE FUNCTION count_released_assistance();
            REVOKE ALL ON FUNCTION count_released_assistance() FROM PUBLIC;

            CREATE OR REPLACE FUNCTION check_distribution_kind() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM assistance_distributions d, assistance_allocations a, assistance_approved_items p, assistance_request_items i
                    WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.distribution_id
                        AND a.tenant_id = NEW.tenant_id AND a.id = NEW.allocation_id
                        AND p.tenant_id = a.tenant_id AND p.id = a.approved_item_id
                        AND i.tenant_id = p.tenant_id AND i.id = p.request_item_id AND i.kind <> d.kind) THEN
                    RAISE check_violation USING MESSAGE = 'A delivery is of money or in kind, never both.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER assistance_distribution_items_kind BEFORE INSERT ON assistance_distribution_items
                FOR EACH ROW EXECUTE FUNCTION check_distribution_kind();

            -- Amounts are stored in the organization's currency, so it cannot change under them.
            CREATE OR REPLACE FUNCTION protect_currency_in_use() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE
                previous text := current_setting('app.current_tenant_id', true);
                in_use boolean;
            BEGIN
                -- Row-level security hides the requests unless the tenant is set; only for this check.
                PERFORM set_config('app.current_tenant_id', OLD.id::text, true);
                in_use := EXISTS (SELECT 1 FROM assistance_request_items WHERE tenant_id = OLD.id AND kind = 'money');
                PERFORM set_config('app.current_tenant_id', COALESCE(previous, ''), true);

                IF in_use THEN
                    RAISE check_violation USING MESSAGE = 'The currency cannot change once money has been requested.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER tenants_currency_in_use BEFORE UPDATE ON tenants
                FOR EACH ROW WHEN (OLD.currency_code IS DISTINCT FROM NEW.currency_code) EXECUTE FUNCTION protect_currency_in_use();
            SQL);

        $this->secureTenantTable('assistance_allocation_releases', 'SELECT, INSERT (id, tenant_id, assistance_request_id, allocation_id, quantity, reason, released_by_user_id)');
        $this->secureTenantTable('assistance_request_closures', 'SELECT, INSERT (id, tenant_id, assistance_request_id, reason, closed_by_user_id)');

        $isApproved = fn (string $table) => "EXISTS (SELECT 1 FROM assistance_requests r WHERE r.tenant_id = {$table}.tenant_id
            AND r.id = {$table}.assistance_request_id AND r.status = 'approved')";

        DB::unprepared(<<<SQL
            CREATE POLICY assistance_allocation_releases_need_approval ON assistance_allocation_releases AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK ({$isApproved('assistance_allocation_releases')});
            CREATE POLICY assistance_request_closures_need_approval ON assistance_request_closures AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK ({$isApproved('assistance_request_closures')});
            -- Closing needs a record made in the same transaction; an earlier one does not count.
            CREATE POLICY assistance_requests_record_closing ON assistance_requests AS RESTRICTIVE
                FOR UPDATE TO {$role} USING (true) WITH CHECK (status <> 'closed' OR EXISTS (SELECT 1 FROM assistance_request_closures c
                    WHERE c.tenant_id = assistance_requests.tenant_id AND c.assistance_request_id = assistance_requests.id AND c.created_at = now()));
            -- Whoever gave the final approval does not also record the handover.
            CREATE POLICY assistance_distributions_not_by_final_approver ON assistance_distributions AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK (NOT EXISTS (SELECT 1 FROM approval_requests a
                    JOIN approval_actions x ON x.tenant_id = a.tenant_id AND x.approval_request_id = a.id
                    JOIN approval_workflow_steps s ON s.tenant_id = x.tenant_id AND s.id = x.step_id
                    WHERE a.tenant_id = assistance_distributions.tenant_id AND a.assistance_request_id = assistance_distributions.assistance_request_id
                        AND a.status = 'approved' AND x.actor_user_id = assistance_distributions.recorded_by_user_id
                        AND NOT EXISTS (SELECT 1 FROM approval_workflow_steps later WHERE later.tenant_id = s.tenant_id
                            AND later.workflow_version_id = s.workflow_version_id AND later.step_order > s.step_order)));
            SQL);
    }

    public function down(): void
    {
        $this->ensureNoRequests([
            'tenants', 'assistance_allocations', 'assistance_allocation_releases', 'assistance_distributions',
            'assistance_distribution_items', 'assistance_request_closures', 'assistance_request_items',
        ], 'the record of closed requests and released support');
        $role = $this->runtimeRole();

        DB::unprepared(<<<SQL
            DROP POLICY assistance_distributions_not_by_final_approver ON assistance_distributions;
            DROP POLICY assistance_requests_record_closing ON assistance_requests;
            DROP TRIGGER tenants_currency_in_use ON tenants;
            DROP TRIGGER assistance_distribution_items_kind ON assistance_distribution_items;
            DROP TABLE assistance_request_closures;
            DROP TABLE assistance_allocation_releases;
            DROP FUNCTION protect_currency_in_use(), check_distribution_kind(), count_released_assistance();
            ALTER TABLE assistance_distributions DROP CONSTRAINT assistance_distributions_kind_check, DROP COLUMN kind;
            ALTER TABLE assistance_request_items RENAME COLUMN estimated_unit_value TO estimated_value;
            ALTER TABLE assistance_requests
                ADD COLUMN closed_at timestamptz(0), ADD COLUMN closed_by_user_id uuid, ADD COLUMN close_reason text,
                ADD FOREIGN KEY (tenant_id, closed_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                ADD CONSTRAINT assistance_requests_closed_check CHECK (
                    num_nonnulls(closed_at, closed_by_user_id, close_reason) IN (0, 3) AND (status <> 'closed' OR closed_at IS NOT NULL));
            ALTER TABLE assistance_allocations
                ADD COLUMN released_at timestamptz(0), ADD COLUMN released_by_user_id uuid, ADD COLUMN release_reason text,
                ADD FOREIGN KEY (tenant_id, released_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                ADD CONSTRAINT assistance_allocations_released_check CHECK (
                    num_nonnulls(released_at, released_by_user_id, release_reason) = CASE WHEN released_quantity > 0 THEN 3 ELSE 0 END);
            GRANT UPDATE (closed_at, closed_by_user_id, close_reason) ON assistance_requests TO {$role};
            GRANT UPDATE (released_quantity, released_at, released_by_user_id, release_reason) ON assistance_allocations TO {$role};
            SQL);
    }

    /** Existing requests would need decisions that a migration cannot take, such as what an estimated value meant. */
    private function ensureUnused(): void
    {
        // Row-level security also binds the owner, so tenants are looked at one at a time.
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::select("select set_config('app.current_tenant_id', ?, true)", [$tenantId]);

            if (DB::table('assistance_requests')->exists()) {
                throw new RuntimeException('There are already assistance requests. This migration must run before Milestone 5 is used.');
            }
        }

        DB::select("select set_config('app.current_tenant_id', '', true)");
    }
};
