<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Books are closed through a date. Every closing and reopening adds a row, and the latest one counts. */
return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE financial_closings (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                -- Given by the trigger, so that the latest row is certain.
                number integer NOT NULL,
                -- The last closed day. Null when everything was opened again.
                closed_through date,
                -- Why the books were opened again.
                reason text,
                closed_by_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT uq_financial_closing_number UNIQUE (tenant_id, number),
                FOREIGN KEY (tenant_id, closed_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT
            );

            CREATE OR REPLACE FUNCTION check_financial_closing() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE previous financial_closings%ROWTYPE;
            BEGIN
                -- Waits for postings that have begun, and makes later ones wait.
                PERFORM pg_advisory_xact_lock(hashtextextended('financial_closing:' || NEW.tenant_id, 0));
                SELECT * INTO previous FROM financial_closings WHERE tenant_id = NEW.tenant_id ORDER BY number DESC LIMIT 1;
                NEW.number := COALESCE(previous.number, 0) + 1;

                IF NEW.closed_through IS NOT DISTINCT FROM previous.closed_through THEN
                    RAISE check_violation USING MESSAGE = 'The books are already closed through this day.';
                ELSIF previous.closed_through IS NOT NULL AND COALESCE(NEW.closed_through < previous.closed_through, true) AND NEW.reason IS NULL THEN
                    RAISE check_violation USING MESSAGE = 'Opening the books again needs a reason.';
                -- Today stays open, so that there is always an open day for corrections.
                ELSIF NEW.closed_through >= (SELECT (now() AT TIME ZONE timezone)::date FROM tenants WHERE id = NEW.tenant_id) THEN
                    RAISE check_violation USING MESSAGE = 'Only past days can be closed.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_closings_check BEFORE INSERT ON financial_closings FOR EACH ROW EXECUTE FUNCTION check_financial_closing();

            CREATE OR REPLACE FUNCTION check_books_are_open() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                -- Postings do not wait for each other here, only for a closing. What follows sees its result.
                PERFORM pg_advisory_xact_lock_shared(hashtextextended('financial_closing:' || NEW.tenant_id, 0));

                IF NEW.transaction_date <= (SELECT closed_through FROM financial_closings WHERE tenant_id = NEW.tenant_id ORDER BY number DESC LIMIT 1) THEN
                    RAISE check_violation USING MESSAGE = 'The books are closed for this date.';
                END IF;

                RETURN NULL;
            END $$;
            -- Unlike the check of balances, this one cannot be postponed.
            CREATE TRIGGER financial_transactions_open_books AFTER UPDATE ON financial_transactions
                FOR EACH ROW WHEN (NEW.status = 'posted') EXECUTE FUNCTION check_books_are_open();
            SQL);

        $this->secureTenantTable('financial_closings', 'SELECT, INSERT (id, tenant_id, closed_through, reason, closed_by_user_id)');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER financial_transactions_open_books ON financial_transactions;
            DROP TABLE financial_closings;
            DROP FUNCTION check_books_are_open(), check_financial_closing();
            SQL);
    }
};
