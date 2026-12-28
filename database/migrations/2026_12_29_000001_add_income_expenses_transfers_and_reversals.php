<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A reversal is a transaction of the same type and amount in the opposite direction. The original never changes. */
return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE financial_transactions
                ADD COLUMN method varchar(20),
                -- Who paid or was paid. Personal, so it needs its own permission.
                ADD COLUMN counterparty_name varchar(255),
                ADD COLUMN reverses_transaction_id uuid,
                ADD COLUMN reversal_kind varchar(20),
                ADD COLUMN reversal_reason text,
                ADD CONSTRAINT uq_financial_transaction_content UNIQUE (tenant_id, id, type, amount, currency),
                ADD CONSTRAINT financial_transactions_reverses_foreign FOREIGN KEY (tenant_id, reverses_transaction_id, type, amount, currency)
                    REFERENCES financial_transactions (tenant_id, id, type, amount, currency) ON DELETE RESTRICT,
                ADD CONSTRAINT financial_transactions_reversal_check CHECK (
                    num_nonnulls(reverses_transaction_id, reversal_kind, reversal_reason) IN (0, 3)
                    AND (reversal_kind = 'correction' OR (reversal_kind = 'refund' AND type IN ('income', 'expense')))),
                ADD CONSTRAINT financial_transactions_details_check CHECK (num_nonnulls(method, counterparty_name) = 0
                    OR (type IN ('income', 'expense') AND reverses_transaction_id IS NULL)),
                ADD CONSTRAINT financial_transactions_method_check CHECK (method IN ('cash', 'bank_transfer', 'e_wallet', 'cheque', 'other')),

                -- The same rules as before, and the opposite accounts for a reversal.
                DROP CONSTRAINT financial_transactions_accounts_check,
                ADD CONSTRAINT financial_transactions_accounts_check CHECK (CASE
                    WHEN type IN ('income', 'expense') THEN num_nonnulls(source_account_id, destination_account_id) = 1 AND category_id IS NOT NULL
                        AND (destination_account_id IS NOT NULL) = ((type = 'income') = (reverses_transaction_id IS NULL))
                    WHEN type = 'transfer' THEN num_nulls(source_account_id, destination_account_id) = 0 AND source_account_id <> destination_account_id
                        AND num_nonnulls(category_id, branch_id) = 0
                    -- From the source only if the account was overdrawn, or for a reversal.
                    WHEN type = 'opening_balance' THEN num_nonnulls(source_account_id, destination_account_id) = 1 AND num_nonnulls(category_id, branch_id) = 0
                    ELSE false END),

                -- Reversing income needs two people, although recording it does not.
                DROP CONSTRAINT financial_transactions_two_people_check,
                ADD CONSTRAINT financial_transactions_two_people_check CHECK ((type = 'income' AND reverses_transaction_id IS NULL)
                    OR posted_by_user_id <> recorded_by_user_id);

            -- A cancelled draft of a reversal leaves room for another.
            CREATE UNIQUE INDEX uq_financial_transaction_reversal ON financial_transactions (tenant_id, reverses_transaction_id)
                WHERE status <> 'cancelled';

            CREATE OR REPLACE FUNCTION prepare_financial_transaction() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE
                account_branch uuid;
                original financial_transactions%ROWTYPE;
                posting text[] := '{status, transaction_number, posted_by_user_id, posted_at, cancelled_by_user_id, cancelled_at, updated_at}';
            BEGIN
                IF TG_OP = 'UPDATE' AND NEW.status <> OLD.status AND to_jsonb(NEW) - posting <> to_jsonb(OLD) - posting THEN
                    RAISE check_violation USING MESSAGE = 'A transaction cannot be edited while it is posted or cancelled.';
                END IF;

                SELECT branch_id INTO account_branch FROM financial_accounts
                    WHERE tenant_id = NEW.tenant_id AND id = COALESCE(NEW.source_account_id, NEW.destination_account_id);

                IF NEW.reverses_transaction_id IS NOT NULL THEN
                    SELECT * INTO original FROM financial_transactions WHERE tenant_id = NEW.tenant_id AND id = NEW.reverses_transaction_id;

                    -- Type, amount and currency are part of the foreign key.
                    IF original.status IS DISTINCT FROM 'posted' OR original.reverses_transaction_id IS NOT NULL THEN
                        RAISE check_violation USING MESSAGE = 'Only a posted transaction that is not itself a reversal can be reversed.';
                    ELSIF NEW.category_id IS DISTINCT FROM original.category_id OR NEW.branch_id IS DISTINCT FROM original.branch_id THEN
                        RAISE check_violation USING MESSAGE = 'A reversal has the category and branch of its original.';
                    ELSIF NEW.transaction_date < original.transaction_date THEN
                        RAISE check_violation USING MESSAGE = 'A reversal is not dated before its original.';
                    ELSIF NEW.reversal_kind = 'correction' AND (NEW.source_account_id, NEW.destination_account_id)
                        IS DISTINCT FROM (original.destination_account_id, original.source_account_id) THEN
                        RAISE check_violation USING MESSAGE = 'A correction uses the accounts of its original.';
                    ELSIF NEW.reversal_kind = 'refund' AND account_branch IS DISTINCT FROM NEW.branch_id AND account_branch IS NOT NULL THEN
                        RAISE check_violation USING MESSAGE = 'An account of a branch is used for that branch only.';
                    END IF;
                ELSIF NEW.type IN ('income', 'expense') THEN
                    -- An account of a branch is used for that branch only.
                    NEW.branch_id := COALESCE(account_branch, NEW.branch_id);
                END IF;

                RETURN NEW;
            END $$;

            CREATE OR REPLACE FUNCTION check_financial_posting() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE
                account financial_accounts%ROWTYPE;
                checked integer := 0;
            BEGIN
                -- Always in the same order, so that opposite transfers do not block each other. What
                -- follows a lock sees everything that was posted before it.
                FOR account IN SELECT * FROM financial_accounts WHERE tenant_id = NEW.tenant_id
                    AND id IN (NEW.source_account_id, NEW.destination_account_id) ORDER BY id FOR UPDATE
                LOOP
                    checked := checked + 1;

                    IF NOT account.is_active THEN
                        RAISE check_violation USING MESSAGE = 'The account is not active.';
                    END IF;

                    IF NEW.type <> 'opening_balance' OR NEW.reverses_transaction_id IS NULL THEN
                        -- Compared with the opening balance that still stands, which may be this one.
                        IF EXISTS (SELECT 1 FROM financial_transactions o WHERE o.tenant_id = NEW.tenant_id AND o.type = 'opening_balance'
                            AND o.status = 'posted' AND o.reverses_transaction_id IS NULL AND o.id <> NEW.id
                            AND account.id IN (o.source_account_id, o.destination_account_id)
                            AND (NEW.type = 'opening_balance' OR o.transaction_date > NEW.transaction_date)
                            AND NOT EXISTS (SELECT 1 FROM financial_transactions r WHERE r.tenant_id = o.tenant_id
                                AND r.reverses_transaction_id = o.id AND r.status = 'posted')) THEN
                            RAISE check_violation USING MESSAGE = 'An account has one opening balance, before everything else.';
                        END IF;
                    END IF;

                    IF NEW.type = 'opening_balance' AND NEW.reverses_transaction_id IS NULL AND EXISTS (SELECT 1 FROM financial_movements m
                        WHERE m.tenant_id = NEW.tenant_id AND m.financial_account_id = account.id
                        AND m.type <> 'opening_balance' AND m.transaction_date < NEW.transaction_date) THEN
                        RAISE check_violation USING MESSAGE = 'There are transactions before the opening balance.';
                    END IF;

                    IF account.id = NEW.source_account_id AND NOT account.allows_overdraft AND (SELECT sum(m.change) FROM financial_movements m
                        WHERE m.tenant_id = NEW.tenant_id AND m.financial_account_id = account.id) < 0 THEN
                        RAISE check_violation USING MESSAGE = 'The account does not hold enough money.';
                    END IF;
                END LOOP;

                -- Never pass because the accounts could not be seen, such as from another tenant at commit.
                IF checked <> num_nonnulls(NEW.source_account_id, NEW.destination_account_id) THEN
                    RAISE check_violation USING MESSAGE = 'The accounts could not be checked.';
                END IF;

                RETURN NULL;
            END $$;

            -- Checked at once, unless two postings that belong together ask to be checked after both.
            DROP TRIGGER financial_transactions_posting ON financial_transactions;
            CREATE CONSTRAINT TRIGGER financial_transactions_posting AFTER UPDATE ON financial_transactions
                DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW WHEN (NEW.status = 'posted') EXECUTE FUNCTION check_financial_posting();
            SQL);

        $role = $this->runtimeRole();

        // What a reversal reverses, and why, is fixed from the start.
        DB::unprepared(<<<SQL
            GRANT INSERT (method, counterparty_name, reverses_transaction_id, reversal_kind, reversal_reason),
                UPDATE (method, counterparty_name) ON financial_transactions TO {$role};
            SQL);
    }

    /** Only while there are no reversals: the older rules do not know them. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            -- A constraint checks every row. A query would see none, because row-level security applies to the owner too.
            ALTER TABLE financial_transactions ADD CONSTRAINT financial_transactions_no_reversals_check CHECK (reverses_transaction_id IS NULL);
            DROP TRIGGER financial_transactions_posting ON financial_transactions;
            DROP INDEX uq_financial_transaction_reversal;
            ALTER TABLE financial_transactions
                DROP CONSTRAINT financial_transactions_no_reversals_check,
                DROP CONSTRAINT financial_transactions_reversal_check,
                DROP CONSTRAINT financial_transactions_details_check,
                DROP CONSTRAINT financial_transactions_method_check,
                DROP CONSTRAINT financial_transactions_accounts_check,
                DROP CONSTRAINT financial_transactions_two_people_check,
                DROP CONSTRAINT financial_transactions_reverses_foreign,
                DROP CONSTRAINT uq_financial_transaction_content,
                DROP COLUMN method, DROP COLUMN counterparty_name, DROP COLUMN reverses_transaction_id,
                DROP COLUMN reversal_kind, DROP COLUMN reversal_reason,
                ADD CONSTRAINT financial_transactions_accounts_check CHECK (CASE type
                    WHEN 'income' THEN source_account_id IS NULL AND destination_account_id IS NOT NULL AND category_id IS NOT NULL
                    WHEN 'expense' THEN source_account_id IS NOT NULL AND destination_account_id IS NULL AND category_id IS NOT NULL
                    WHEN 'transfer' THEN num_nulls(source_account_id, destination_account_id) = 0 AND source_account_id <> destination_account_id
                        AND num_nonnulls(category_id, branch_id) = 0
                    WHEN 'opening_balance' THEN num_nonnulls(source_account_id, destination_account_id) = 1 AND num_nonnulls(category_id, branch_id) = 0
                    ELSE false END),
                ADD CONSTRAINT financial_transactions_two_people_check CHECK (type = 'income' OR posted_by_user_id <> recorded_by_user_id);

            CREATE OR REPLACE FUNCTION prepare_financial_transaction() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE account_branch uuid;
            BEGIN
                IF TG_OP = 'UPDATE' AND NEW.status <> OLD.status
                    AND (NEW.version, NEW.transaction_date, NEW.amount, NEW.source_account_id, NEW.destination_account_id, NEW.category_id, NEW.branch_id, NEW.description, NEW.reference)
                    IS DISTINCT FROM (OLD.version, OLD.transaction_date, OLD.amount, OLD.source_account_id, OLD.destination_account_id, OLD.category_id, OLD.branch_id, OLD.description, OLD.reference) THEN
                    RAISE check_violation USING MESSAGE = 'A transaction cannot be edited while it is posted or cancelled.';
                END IF;

                -- An account of a branch is used for that branch only.
                IF NEW.type IN ('income', 'expense') THEN
                    SELECT branch_id INTO account_branch FROM financial_accounts
                        WHERE tenant_id = NEW.tenant_id AND id = COALESCE(NEW.source_account_id, NEW.destination_account_id);
                    NEW.branch_id := COALESCE(account_branch, NEW.branch_id);
                END IF;

                RETURN NEW;
            END $$;

            CREATE OR REPLACE FUNCTION check_financial_posting() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE account financial_accounts%ROWTYPE;
            BEGIN
                -- Always in the same order, so that opposite transfers do not block each other. What
                -- follows a lock sees everything that was posted before it.
                FOR account IN SELECT * FROM financial_accounts WHERE tenant_id = NEW.tenant_id
                    AND id IN (NEW.source_account_id, NEW.destination_account_id) ORDER BY id FOR UPDATE
                LOOP
                    IF NOT account.is_active THEN
                        RAISE check_violation USING MESSAGE = 'The account is not active.';
                    END IF;

                    IF NEW.type = 'opening_balance' THEN
                        IF EXISTS (SELECT 1 FROM financial_movements m WHERE m.tenant_id = NEW.tenant_id AND m.financial_account_id = account.id
                            AND m.transaction_id <> NEW.id AND (m.type = 'opening_balance' OR m.transaction_date < NEW.transaction_date)) THEN
                            RAISE check_violation USING MESSAGE = 'An account has one opening balance, before everything else.';
                        END IF;
                    ELSIF EXISTS (SELECT 1 FROM financial_movements m WHERE m.tenant_id = NEW.tenant_id AND m.financial_account_id = account.id
                        AND m.type = 'opening_balance' AND m.transaction_date > NEW.transaction_date) THEN
                        RAISE check_violation USING MESSAGE = 'The date is before the opening balance.';
                    END IF;

                    IF account.id = NEW.source_account_id AND NOT account.allows_overdraft AND (SELECT sum(m.change) FROM financial_movements m
                        WHERE m.tenant_id = NEW.tenant_id AND m.financial_account_id = account.id) < 0 THEN
                        RAISE check_violation USING MESSAGE = 'The account does not hold enough money.';
                    END IF;
                END LOOP;

                RETURN NULL;
            END $$;
            CREATE TRIGGER financial_transactions_posting AFTER UPDATE ON financial_transactions
                FOR EACH ROW WHEN (NEW.status = 'posted') EXECUTE FUNCTION check_financial_posting();
            SQL);
    }
};
