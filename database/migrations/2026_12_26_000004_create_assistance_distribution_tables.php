<?php

use App\Domain\Assistance\Database\KeepsAssistanceRequests;
use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    use KeepsAssistanceRequests, SecuresTenantTables;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Part of an approved item, set aside for delivery.
            CREATE TABLE assistance_allocations (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                assistance_request_id uuid NOT NULL,
                approved_item_id uuid NOT NULL,
                branch_id uuid NOT NULL,
                quantity numeric(14, 2) NOT NULL CHECK (quantity > 0),
                -- Kept by triggers on deliveries; the application cannot write it.
                delivered_quantity numeric(14, 2) NOT NULL DEFAULT 0,
                -- Given back to the approved item because it will not be delivered.
                released_quantity numeric(14, 2) NOT NULL DEFAULT 0,
                planned_on date,
                funding_note varchar(500),
                client_reference uuid NOT NULL,
                allocated_by_user_id uuid NOT NULL,
                released_at timestamptz(0),
                released_by_user_id uuid,
                release_reason text,
                created_at timestamptz(0),
                updated_at timestamptz(0),
                UNIQUE (tenant_id, id),
                UNIQUE (tenant_id, id, assistance_request_id),
                CONSTRAINT uq_allocation_client_reference UNIQUE (tenant_id, client_reference),
                CONSTRAINT allocations_approved_item_foreign FOREIGN KEY (tenant_id, approved_item_id, assistance_request_id)
                    REFERENCES assistance_approved_items (tenant_id, id, assistance_request_id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, allocated_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, released_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT assistance_allocations_total_check CHECK (
                    delivered_quantity >= 0 AND released_quantity >= 0 AND delivered_quantity + released_quantity <= quantity),
                CONSTRAINT assistance_allocations_released_check CHECK (
                    num_nonnulls(released_at, released_by_user_id, release_reason) = CASE WHEN released_quantity > 0 THEN 3 ELSE 0 END)
            );
            CREATE INDEX assistance_allocations_request_index ON assistance_allocations (tenant_id, assistance_request_id);
            CREATE INDEX assistance_allocations_item_index ON assistance_allocations (tenant_id, approved_item_id);

            -- One actual handover.
            CREATE TABLE assistance_distributions (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                assistance_request_id uuid NOT NULL,
                branch_id uuid NOT NULL,
                distributed_on date NOT NULL,
                delivery_method varchar(20) NOT NULL CHECK (delivery_method IN
                    ('cash', 'bank_transfer', 'e_wallet', 'voucher', 'collection', 'home_delivery', 'other')),
                payment_reference varchar(100),
                -- A beneficiary on record, or someone else who took it for them.
                recipient_beneficiary_id uuid,
                recipient_name varchar(255),
                recipient_relationship varchar(100),
                acknowledgement varchar(20) NOT NULL CHECK (acknowledgement IN ('signature', 'fingerprint', 'electronic', 'verbal', 'none')),
                notes text,
                client_reference uuid NOT NULL,
                recorded_by_user_id uuid NOT NULL,
                reversed_at timestamptz(0),
                reversed_by_user_id uuid,
                reversal_reason text,
                -- The database's time, to the microsecond: items can only be added in the same transaction.
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz(0),
                UNIQUE (tenant_id, id),
                UNIQUE (tenant_id, id, assistance_request_id),
                CONSTRAINT uq_distribution_client_reference UNIQUE (tenant_id, client_reference),
                FOREIGN KEY (tenant_id, assistance_request_id) REFERENCES assistance_requests (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, recipient_beneficiary_id) REFERENCES beneficiaries (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, recorded_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, reversed_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT assistance_distributions_recipient_check CHECK (
                    num_nonnulls(recipient_beneficiary_id, recipient_name) = 1 AND (recipient_name IS NULL) = (recipient_relationship IS NULL)),
                CONSTRAINT assistance_distributions_reversed_check CHECK (num_nonnulls(reversed_at, reversed_by_user_id, reversal_reason) IN (0, 3))
            );
            CREATE INDEX assistance_distributions_request_index ON assistance_distributions (tenant_id, assistance_request_id);
            CREATE INDEX assistance_distributions_date_index ON assistance_distributions (tenant_id, distributed_on);

            CREATE TABLE assistance_distribution_items (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                distribution_id uuid NOT NULL,
                assistance_request_id uuid NOT NULL,
                allocation_id uuid NOT NULL,
                quantity numeric(14, 2) NOT NULL CHECK (quantity > 0),
                created_at timestamptz(0) NOT NULL DEFAULT now(),
                CONSTRAINT uq_distribution_allocation UNIQUE (tenant_id, distribution_id, allocation_id),
                CONSTRAINT distribution_items_distribution_foreign FOREIGN KEY (tenant_id, distribution_id, assistance_request_id)
                    REFERENCES assistance_distributions (tenant_id, id, assistance_request_id) ON DELETE RESTRICT,
                CONSTRAINT distribution_items_allocation_foreign FOREIGN KEY (tenant_id, allocation_id, assistance_request_id)
                    REFERENCES assistance_allocations (tenant_id, id, assistance_request_id) ON DELETE RESTRICT
            );
            CREATE INDEX assistance_distribution_items_allocation_index ON assistance_distribution_items (tenant_id, allocation_id);

            -- The branch the subject is in at this moment, whatever the application supplies.
            CREATE OR REPLACE FUNCTION set_assistance_branch() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                NEW.branch_id := (SELECT COALESCE(f.branch_id, b.branch_id) FROM assistance_requests r
                    LEFT JOIN families f ON f.tenant_id = r.tenant_id AND f.id = r.family_id
                    LEFT JOIN beneficiaries b ON b.tenant_id = r.tenant_id AND b.id = r.beneficiary_id
                    WHERE r.tenant_id = NEW.tenant_id AND r.id = NEW.assistance_request_id);

                IF NEW.branch_id IS NULL THEN
                    RAISE foreign_key_violation USING MESSAGE = 'The request does not exist in this tenant.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER assistance_allocations_branch BEFORE INSERT ON assistance_allocations
                FOR EACH ROW EXECUTE FUNCTION set_assistance_branch();
            CREATE TRIGGER assistance_distributions_branch BEFORE INSERT ON assistance_distributions
                FOR EACH ROW EXECUTE FUNCTION set_assistance_branch();

            -- The functions below keep the totals, and check constraints then refuse more than was
            -- approved or allocated. They run as the owner, because the application has no privilege
            -- to write totals. Row-level security binds the owner too, so they stay in the tenant.
            CREATE OR REPLACE FUNCTION count_allocated_assistance() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE change numeric(14, 2);
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    change := NEW.quantity;
                ELSE
                    change := OLD.released_quantity - NEW.released_quantity;

                    IF change > 0 THEN
                        RAISE check_violation USING MESSAGE = 'A release cannot be undone.';
                    END IF;
                END IF;

                UPDATE assistance_approved_items SET allocated_quantity = allocated_quantity + change
                    WHERE tenant_id = NEW.tenant_id AND id = NEW.approved_item_id;

                IF NOT FOUND THEN
                    RAISE foreign_key_violation USING MESSAGE = 'The approved item does not exist in this tenant.';
                END IF;

                RETURN NULL;
            END $$;
            CREATE TRIGGER assistance_allocations_count AFTER INSERT OR UPDATE OF released_quantity ON assistance_allocations
                FOR EACH ROW EXECUTE FUNCTION count_allocated_assistance();

            CREATE OR REPLACE FUNCTION count_delivered_assistance() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            BEGIN
                UPDATE assistance_allocations SET delivered_quantity = delivered_quantity + NEW.quantity
                    WHERE tenant_id = NEW.tenant_id AND id = NEW.allocation_id;

                IF NOT FOUND THEN
                    RAISE foreign_key_violation USING MESSAGE = 'The allocation does not exist in this tenant.';
                END IF;

                RETURN NULL;
            END $$;
            CREATE TRIGGER assistance_distribution_items_count AFTER INSERT ON assistance_distribution_items
                FOR EACH ROW EXECUTE FUNCTION count_delivered_assistance();

            CREATE OR REPLACE FUNCTION count_reversed_assistance() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            BEGIN
                UPDATE assistance_allocations a SET delivered_quantity = a.delivered_quantity - i.quantity
                    FROM assistance_distribution_items i
                    WHERE i.tenant_id = NEW.tenant_id AND i.distribution_id = NEW.id AND a.tenant_id = i.tenant_id AND a.id = i.allocation_id;

                RETURN NULL;
            END $$;
            CREATE TRIGGER assistance_distributions_count AFTER UPDATE ON assistance_distributions
                FOR EACH ROW WHEN (OLD.reversed_at IS NULL AND NEW.reversed_at IS NOT NULL) EXECUTE FUNCTION count_reversed_assistance();

            REVOKE ALL ON FUNCTION count_allocated_assistance(), count_delivered_assistance(), count_reversed_assistance() FROM PUBLIC;
            SQL);

        $this->secureTenantTable('assistance_allocations', 'SELECT, INSERT (id, tenant_id, assistance_request_id, approved_item_id, quantity,
            planned_on, funding_note, client_reference, allocated_by_user_id, created_at, updated_at),
            UPDATE (released_quantity, released_at, released_by_user_id, release_reason, updated_at)');
        $this->secureTenantTable('assistance_distributions', 'SELECT, INSERT (id, tenant_id, assistance_request_id, distributed_on, delivery_method,
            payment_reference, recipient_beneficiary_id, recipient_name, recipient_relationship, acknowledgement, notes, client_reference,
            recorded_by_user_id, updated_at),
            UPDATE (reversed_at, reversed_by_user_id, reversal_reason, updated_at)');
        $this->secureTenantTable('assistance_distribution_items', 'SELECT, INSERT (id, tenant_id, distribution_id, assistance_request_id, allocation_id, quantity)');

        $role = $this->runtimeRole();
        $isApproved = fn (string $table) => "EXISTS (SELECT 1 FROM assistance_requests r WHERE r.tenant_id = {$table}.tenant_id
            AND r.id = {$table}.assistance_request_id AND r.status = 'approved')";

        DB::unprepared(<<<SQL
            CREATE POLICY assistance_allocations_need_approval ON assistance_allocations AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK ({$isApproved('assistance_allocations')});
            CREATE POLICY assistance_distributions_need_approval ON assistance_distributions AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK ({$isApproved('assistance_distributions')});
            CREATE POLICY assistance_distributions_protect_history ON assistance_distributions AS RESTRICTIVE
                FOR UPDATE TO {$role} USING (reversed_at IS NULL) WITH CHECK (true);
            CREATE POLICY assistance_distribution_items_with_delivery ON assistance_distribution_items AS RESTRICTIVE
                FOR INSERT TO {$role} WITH CHECK (EXISTS (SELECT 1 FROM assistance_distributions d WHERE d.tenant_id = assistance_distribution_items.tenant_id
                    AND d.id = assistance_distribution_items.distribution_id AND d.reversed_at IS NULL AND d.created_at = now()));
            SQL);
    }

    public function down(): void
    {
        $this->ensureNoRequests(['assistance_allocations', 'assistance_distributions', 'assistance_distribution_items'], 'the record of deliveries');

        DB::unprepared(<<<'SQL'
            DROP TABLE assistance_distribution_items;
            DROP TABLE assistance_distributions;
            DROP TABLE assistance_allocations;
            DROP FUNCTION count_reversed_assistance(), count_delivered_assistance(), count_allocated_assistance(), set_assistance_branch();
            SQL);
    }
};
