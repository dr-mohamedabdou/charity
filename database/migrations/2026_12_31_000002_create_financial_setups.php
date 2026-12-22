<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The day from which an organization pays its deliveries of money from accounts. Decided once. */
return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE financial_setups (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                starts_on date NOT NULL,
                assistance_category_id uuid NOT NULL,
                -- For money that comes back from a delivery made before the start.
                refund_category_id uuid NOT NULL,
                -- Only for the foreign keys: one category is of expenses, the other of income.
                assistance_direction varchar(20) NOT NULL GENERATED ALWAYS AS ('expense') STORED,
                refund_direction varchar(20) NOT NULL GENERATED ALWAYS AS ('income') STORED,
                set_up_by_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT uq_financial_setup_tenant UNIQUE (tenant_id),
                FOREIGN KEY (tenant_id, assistance_category_id, assistance_direction) REFERENCES financial_categories (tenant_id, id, direction) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, refund_category_id, refund_direction) REFERENCES financial_categories (tenant_id, id, direction) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, set_up_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT
            );

            CREATE OR REPLACE FUNCTION check_financial_setup() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                -- Waits for postings and deliveries of money that have begun, and makes later ones wait.
                PERFORM pg_advisory_xact_lock(hashtextextended('financial_closing:' || NEW.tenant_id, 0));
                -- So that nobody ends them at this moment.
                PERFORM 1 FROM financial_categories WHERE tenant_id = NEW.tenant_id AND id IN (NEW.assistance_category_id, NEW.refund_category_id)
                    ORDER BY id FOR SHARE;

                IF EXISTS (SELECT 1 FROM financial_categories WHERE tenant_id = NEW.tenant_id
                    AND id IN (NEW.assistance_category_id, NEW.refund_category_id) AND NOT is_active) THEN
                    RAISE check_violation USING MESSAGE = 'The categories must be active.';
                -- Only the opening balances reflect what was delivered before. Today cannot be closed, so the start is never in the future.
                ELSIF NOT COALESCE((SELECT closed_through FROM financial_closings WHERE tenant_id = NEW.tenant_id ORDER BY number DESC LIMIT 1) >= NEW.starts_on - 1, false) THEN
                    RAISE check_violation USING MESSAGE = 'The books must be closed through the day before the start.';
                ELSIF EXISTS (SELECT 1 FROM assistance_distributions WHERE tenant_id = NEW.tenant_id AND kind = 'money'
                    AND delivery_method <> 'voucher' AND reversed_at IS NULL AND distributed_on >= NEW.starts_on) THEN
                    RAISE check_violation USING MESSAGE = 'Money was already delivered on or after this day without a payment.';
                -- A mistake and its correction, both before the start, add up to nothing. A refund counts itself.
                ELSIF EXISTS (SELECT 1 FROM financial_transactions t WHERE t.tenant_id = NEW.tenant_id AND t.status = 'posted' AND t.transaction_date < NEW.starts_on
                    AND t.reversal_kind IS DISTINCT FROM 'correction'
                    AND NOT EXISTS (SELECT 1 FROM financial_transactions r WHERE r.tenant_id = t.tenant_id AND r.reverses_transaction_id = t.id
                        AND r.status = 'posted' AND r.transaction_date < NEW.starts_on)) THEN
                    RAISE check_violation USING MESSAGE = 'Transactions were already posted before this day.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_setups_check BEFORE INSERT ON financial_setups FOR EACH ROW EXECUTE FUNCTION check_financial_setup();
            CREATE TRIGGER financial_setups_isolation BEFORE INSERT ON financial_setups FOR EACH ROW EXECUTE FUNCTION require_read_committed();

            CREATE OR REPLACE FUNCTION keep_books_closed_before_start() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                -- The check before this one holds the lock, so a setup is either visible here or not yet begun.
                IF NOT COALESCE(NEW.closed_through >= (SELECT starts_on - 1 FROM financial_setups WHERE tenant_id = NEW.tenant_id),
                    NOT EXISTS (SELECT 1 FROM financial_setups WHERE tenant_id = NEW.tenant_id)) THEN
                    RAISE check_violation USING MESSAGE = 'The books stay closed for the days before the start.';
                END IF;

                RETURN NULL;
            END $$;
            CREATE TRIGGER financial_closings_start AFTER INSERT ON financial_closings FOR EACH ROW EXECUTE FUNCTION keep_books_closed_before_start();

            CREATE OR REPLACE FUNCTION keep_setup_categories() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM financial_setups WHERE tenant_id = NEW.tenant_id AND NEW.id IN (assistance_category_id, refund_category_id)) THEN
                    RAISE check_violation USING MESSAGE = 'Payments of assistance need this category.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_categories_setup BEFORE UPDATE ON financial_categories
                FOR EACH ROW WHEN (OLD.is_active AND NOT NEW.is_active) EXECUTE FUNCTION keep_setup_categories();
            CREATE TRIGGER financial_categories_isolation BEFORE UPDATE ON financial_categories
                FOR EACH ROW WHEN (OLD.is_active AND NOT NEW.is_active) EXECUTE FUNCTION require_read_committed();
            SQL);

        $this->secureTenantTable('financial_setups', 'SELECT, INSERT (id, tenant_id, starts_on, assistance_category_id, refund_category_id, set_up_by_user_id)');
    }

    /** Only while no organization is set up: the start says which deliveries need no payment. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            -- A constraint checks every row. A query would see none, because row-level security applies to the owner too.
            ALTER TABLE financial_setups ADD CONSTRAINT financial_setups_none_check CHECK (false);
            DROP TRIGGER financial_categories_isolation ON financial_categories;
            DROP TRIGGER financial_categories_setup ON financial_categories;
            DROP TRIGGER financial_closings_start ON financial_closings;
            DROP TABLE financial_setups;
            DROP FUNCTION keep_setup_categories(), keep_books_closed_before_start(), check_financial_setup();
            SQL);
    }
};
