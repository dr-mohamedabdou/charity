<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Checks of balances and closed books wait for others with a lock, and then look at what they saved.
 * At a stricter isolation level they would still see what was there before, and let too much through.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION require_read_committed() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE check_violation USING MESSAGE = 'Finance needs the isolation level READ COMMITTED.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_transactions_isolation BEFORE UPDATE ON financial_transactions
                FOR EACH ROW WHEN (NEW.status = 'posted') EXECUTE FUNCTION require_read_committed();
            CREATE TRIGGER financial_closings_isolation BEFORE INSERT ON financial_closings
                FOR EACH ROW EXECUTE FUNCTION require_read_committed();
            CREATE TRIGGER financial_accounts_isolation BEFORE UPDATE ON financial_accounts
                FOR EACH ROW WHEN (OLD.is_active AND NOT NEW.is_active) EXECUTE FUNCTION require_read_committed();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER financial_accounts_isolation ON financial_accounts;
            DROP TRIGGER financial_closings_isolation ON financial_closings;
            DROP TRIGGER financial_transactions_isolation ON financial_transactions;
            DROP FUNCTION require_read_committed();
            SQL);
    }
};
