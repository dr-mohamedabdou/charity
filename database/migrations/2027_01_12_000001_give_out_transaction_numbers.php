<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Whoever chooses a number could leave gaps, or take the highest one, after which nothing can be posted. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION number_financial_transaction() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                -- Held until the end of the transaction, so numbers neither repeat nor skip.
                PERFORM pg_advisory_xact_lock(hashtextextended('financial_transaction_number:' || NEW.tenant_id, 0));
                NEW.transaction_number := (SELECT COALESCE(max(transaction_number), 0) + 1 FROM financial_transactions WHERE tenant_id = NEW.tenant_id);

                RETURN NEW;
            END $$;
            -- After financial_transactions_isolation, because triggers run in the order of their names: at another level, the number would be old.
            CREATE TRIGGER financial_transactions_number BEFORE UPDATE ON financial_transactions
                FOR EACH ROW WHEN (NEW.status = 'posted' AND OLD.status <> 'posted') EXECUTE FUNCTION number_financial_transaction();
            SQL);
    }

    /** Refuses whatever the migration before it refuses, so that a rollback does not stop between them. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER financial_transactions_number ON financial_transactions;
            DROP FUNCTION number_financial_transaction();
            SQL);
        DB::beginTransaction();

        try {
            (require __DIR__.'/2027_01_11_000001_strengthen_the_keeping_of_documents.php')->down();
        } finally {
            DB::rollBack();
        }
    }
};
