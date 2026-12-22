<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Accounts, who may use them, categories, and one table of transactions. Balances are never stored. */
return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE financial_accounts (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                -- Null for an account of the whole organization.
                branch_id uuid,
                code varchar(50) NOT NULL,
                name varchar(255) NOT NULL,
                type varchar(20) NOT NULL,
                currency char(3) NOT NULL,
                bank_name varchar(255),
                account_number varchar(50),
                allows_overdraft boolean NOT NULL DEFAULT false,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz(0),
                updated_at timestamptz(0),
                UNIQUE (tenant_id, id),
                UNIQUE (tenant_id, id, currency),
                CONSTRAINT uq_financial_account_code UNIQUE (tenant_id, code),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id) ON DELETE RESTRICT,
                -- The organization's currency, which cannot change while an account uses it.
                CONSTRAINT financial_accounts_currency_foreign FOREIGN KEY (tenant_id, currency)
                    REFERENCES tenants (id, currency_code) ON DELETE RESTRICT,
                CONSTRAINT financial_accounts_type_check CHECK (CASE type
                    WHEN 'cashbox' THEN num_nonnulls(bank_name, account_number) = 0 AND NOT allows_overdraft
                    WHEN 'bank' THEN true
                    WHEN 'e_wallet' THEN bank_name IS NULL AND NOT allows_overdraft
                    ELSE false END)
            );

            -- Who may use an account, now and before. The custodian answers for the money.
            CREATE TABLE financial_account_assignments (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                financial_account_id uuid NOT NULL,
                user_id uuid NOT NULL,
                is_custodian boolean NOT NULL DEFAULT false,
                assigned_by_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                ended_at timestamptz,
                ended_by_user_id uuid,
                FOREIGN KEY (tenant_id, financial_account_id) REFERENCES financial_accounts (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, assigned_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, ended_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT financial_account_assignments_ended_check CHECK ((ended_at IS NULL) = (ended_by_user_id IS NULL))
            );
            CREATE UNIQUE INDEX uq_current_account_assignment ON financial_account_assignments (tenant_id, financial_account_id, user_id)
                WHERE ended_at IS NULL;
            CREATE UNIQUE INDEX uq_current_account_custodian ON financial_account_assignments (tenant_id, financial_account_id)
                WHERE ended_at IS NULL AND is_custodian;
            CREATE INDEX financial_account_assignments_user_index ON financial_account_assignments (tenant_id, user_id) WHERE ended_at IS NULL;

            CREATE TABLE financial_account_events (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                financial_account_id uuid NOT NULL,
                event varchar(20) NOT NULL CHECK (event IN ('created', 'changed', 'deactivated', 'reactivated')),
                -- Values before and after, for a change.
                changes jsonb,
                reason text,
                actor_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY (tenant_id, financial_account_id) REFERENCES financial_accounts (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, actor_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT financial_account_events_reason_check CHECK (event NOT IN ('deactivated', 'reactivated') OR reason IS NOT NULL)
            );
            CREATE INDEX financial_account_events_account_index ON financial_account_events (tenant_id, financial_account_id);

            CREATE TABLE financial_categories (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                code varchar(50) NOT NULL,
                name varchar(255) NOT NULL,
                direction varchar(20) NOT NULL CHECK (direction IN ('income', 'expense')),
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz(0),
                updated_at timestamptz(0),
                UNIQUE (tenant_id, id, direction),
                CONSTRAINT uq_financial_category_code UNIQUE (tenant_id, code)
            );

            -- Money leaves the source and enters the destination. A transfer has both, in one row,
            -- so that one side can never be saved without the other.
            CREATE TABLE financial_transactions (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                type varchar(20) NOT NULL,
                status varchar(20) NOT NULL DEFAULT 'draft',
                -- Given when posted.
                transaction_number integer CHECK (transaction_number >= 1),
                transaction_date date NOT NULL,
                amount numeric(14, 2) NOT NULL,
                currency char(3) NOT NULL,
                source_account_id uuid,
                destination_account_id uuid,
                category_id uuid,
                -- The branch that income or an expense is for; null for the whole organization.
                branch_id uuid,
                description varchar(500),
                reference varchar(100),
                client_reference uuid NOT NULL,
                -- Raised by every edit, so that nobody posts something they have not seen.
                version integer NOT NULL DEFAULT 1,
                recorded_by_user_id uuid NOT NULL,
                posted_by_user_id uuid,
                posted_at timestamptz,
                cancelled_by_user_id uuid,
                cancelled_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz(0),
                UNIQUE (tenant_id, id),
                CONSTRAINT uq_financial_transaction_number UNIQUE (tenant_id, transaction_number),
                CONSTRAINT uq_financial_transaction_client_reference UNIQUE (tenant_id, client_reference),
                -- Both accounts have the transaction's currency.
                CONSTRAINT financial_transactions_source_foreign FOREIGN KEY (tenant_id, source_account_id, currency)
                    REFERENCES financial_accounts (tenant_id, id, currency) ON DELETE RESTRICT,
                CONSTRAINT financial_transactions_destination_foreign FOREIGN KEY (tenant_id, destination_account_id, currency)
                    REFERENCES financial_accounts (tenant_id, id, currency) ON DELETE RESTRICT,
                -- Income has a category of income, and an expense one of expenses.
                CONSTRAINT financial_transactions_category_foreign FOREIGN KEY (tenant_id, category_id, type)
                    REFERENCES financial_categories (tenant_id, id, direction) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, recorded_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, posted_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, cancelled_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT financial_transactions_amount_check CHECK (amount > 0 AND amount <> 'NaN'),
                CONSTRAINT financial_transactions_accounts_check CHECK (CASE type
                    WHEN 'income' THEN source_account_id IS NULL AND destination_account_id IS NOT NULL AND category_id IS NOT NULL
                    WHEN 'expense' THEN source_account_id IS NOT NULL AND destination_account_id IS NULL AND category_id IS NOT NULL
                    WHEN 'transfer' THEN num_nulls(source_account_id, destination_account_id) = 0 AND source_account_id <> destination_account_id
                        AND num_nonnulls(category_id, branch_id) = 0
                    -- From the source only if the account was overdrawn.
                    WHEN 'opening_balance' THEN num_nonnulls(source_account_id, destination_account_id) = 1 AND num_nonnulls(category_id, branch_id) = 0
                    ELSE false END),
                CONSTRAINT financial_transactions_status_check CHECK (status IN ('draft', 'posted', 'cancelled')
                    AND num_nonnulls(transaction_number, posted_by_user_id, posted_at) = CASE status WHEN 'posted' THEN 3 ELSE 0 END
                    AND num_nonnulls(cancelled_by_user_id, cancelled_at) = CASE status WHEN 'cancelled' THEN 2 ELSE 0 END),
                -- Income at the counter may be posted by whoever received it. Everything else needs two people.
                CONSTRAINT financial_transactions_two_people_check CHECK (type = 'income' OR posted_by_user_id <> recorded_by_user_id)
            );
            CREATE INDEX financial_transactions_source_index ON financial_transactions (tenant_id, source_account_id, transaction_date);
            CREATE INDEX financial_transactions_destination_index ON financial_transactions (tenant_id, destination_account_id, transaction_date);
            CREATE INDEX financial_transactions_date_index ON financial_transactions (tenant_id, transaction_date);
            CREATE INDEX financial_transactions_category_index ON financial_transactions (tenant_id, category_id);

            -- What each posted transaction did to each account. It uses the reader's own rights, so
            -- row-level security applies.
            CREATE VIEW financial_movements WITH (security_invoker = true) AS
                SELECT tenant_id, id AS transaction_id, transaction_number, transaction_date, type, currency,
                    destination_account_id AS financial_account_id, 'in' AS direction, amount AS change
                FROM financial_transactions WHERE status = 'posted' AND destination_account_id IS NOT NULL
                UNION ALL
                SELECT tenant_id, id, transaction_number, transaction_date, type, currency, source_account_id, 'out', -amount
                FROM financial_transactions WHERE status = 'posted' AND source_account_id IS NOT NULL;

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
            CREATE TRIGGER financial_transactions_prepare BEFORE INSERT OR UPDATE ON financial_transactions
                FOR EACH ROW EXECUTE FUNCTION prepare_financial_transaction();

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

            CREATE OR REPLACE FUNCTION check_financial_account_end() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                IF (SELECT sum(change) FROM financial_movements WHERE tenant_id = NEW.tenant_id AND financial_account_id = NEW.id) <> 0
                    OR EXISTS (SELECT 1 FROM financial_transactions WHERE tenant_id = NEW.tenant_id AND status = 'draft'
                        AND NEW.id IN (source_account_id, destination_account_id)) THEN
                    RAISE check_violation USING MESSAGE = 'The account still has a balance or drafts.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_accounts_end BEFORE UPDATE ON financial_accounts
                FOR EACH ROW WHEN (OLD.is_active AND NOT NEW.is_active) EXECUTE FUNCTION check_financial_account_end();
            SQL);

        $this->secureTenantTable('financial_accounts', 'SELECT, INSERT, UPDATE (name, bank_name, account_number, allows_overdraft, is_active, updated_at)');
        $this->secureTenantTable('financial_account_assignments', 'SELECT, INSERT (id, tenant_id, financial_account_id, user_id, is_custodian, assigned_by_user_id),
            UPDATE (ended_at, ended_by_user_id)');
        $this->secureTenantTable('financial_account_events', 'SELECT, INSERT (id, tenant_id, financial_account_id, event, changes, reason, actor_user_id)');
        $this->secureTenantTable('financial_categories', 'SELECT, INSERT, UPDATE (name, is_active, updated_at)');
        // A transaction starts as a draft, because its status cannot be supplied.
        $this->secureTenantTable('financial_transactions', 'SELECT, INSERT (id, tenant_id, type, transaction_date, amount, currency, source_account_id,
            destination_account_id, category_id, branch_id, description, reference, client_reference, recorded_by_user_id, updated_at),
            UPDATE (transaction_date, amount, source_account_id, destination_account_id, category_id, branch_id, description, reference, version, status,
            transaction_number, posted_by_user_id, posted_at, cancelled_by_user_id, cancelled_at, updated_at)');

        $role = $this->runtimeRole();

        DB::unprepared(<<<SQL
            GRANT SELECT ON financial_movements TO {$role};
            CREATE POLICY financial_account_assignments_protect_history ON financial_account_assignments AS RESTRICTIVE
                FOR UPDATE TO {$role} USING (ended_at IS NULL) WITH CHECK (true);
            CREATE POLICY financial_transactions_protect_history ON financial_transactions AS RESTRICTIVE
                FOR UPDATE TO {$role} USING (status = 'draft') WITH CHECK (true);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP VIEW financial_movements;
            DROP TABLE financial_transactions, financial_categories, financial_account_events, financial_account_assignments, financial_accounts;
            DROP FUNCTION prepare_financial_transaction(), check_financial_posting(), check_financial_account_end();
            SQL);
    }
};
