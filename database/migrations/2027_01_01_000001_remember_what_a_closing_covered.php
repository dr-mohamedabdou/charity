<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** So that a report of closed days can be repeated exactly, even after the books were opened and changed. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Null for closings made before this migration: what they covered can no longer be known for certain.
            ALTER TABLE financial_closings
                ADD COLUMN last_transaction_number integer,
                ADD COLUMN locked_at timestamptz;

            -- Runs after financial_closings_check, which waits for everything that has begun and makes the rest wait.
            -- So every number up to this one is saved, and later transactions get higher ones. The times of
            -- transactions could not tell, because a closing may begin before one that it waits for.
            CREATE OR REPLACE FUNCTION record_what_closing_covers() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                NEW.last_transaction_number := (SELECT COALESCE(max(transaction_number), 0) FROM financial_transactions WHERE tenant_id = NEW.tenant_id);
                NEW.locked_at := clock_timestamp();

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_closings_covers BEFORE INSERT ON financial_closings FOR EACH ROW EXECUTE FUNCTION record_what_closing_covers();
            SQL);
    }

    /** Only while no closing has recorded it: it cannot be worked out again. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            -- A constraint checks every row. A query would see none, because row-level security applies to the owner too.
            ALTER TABLE financial_closings ADD CONSTRAINT financial_closings_none_check CHECK (last_transaction_number IS NULL);
            DROP TRIGGER financial_closings_covers ON financial_closings;
            DROP FUNCTION record_what_closing_covers();
            ALTER TABLE financial_closings
                DROP CONSTRAINT financial_closings_none_check,
                DROP COLUMN last_transaction_number,
                DROP COLUMN locked_at;
            SQL);
    }
};
