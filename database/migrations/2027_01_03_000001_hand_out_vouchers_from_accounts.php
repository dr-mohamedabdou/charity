<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Vouchers for money are bought in advance and kept in accounts of their own, so handing one out is paid like any
 * other delivery of money. Those that were already handed out stay as they are, without a payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- True for every delivery that exists now, and false for all later ones. The application cannot set it.
            ALTER TABLE assistance_distributions ADD COLUMN before_voucher_accounts boolean NOT NULL DEFAULT true;
            ALTER TABLE assistance_distributions
                ALTER COLUMN before_voucher_accounts SET DEFAULT false,
                DROP CONSTRAINT assistance_distributions_returned_check,
                ADD CONSTRAINT assistance_distributions_returned_check CHECK (returned_on IS NULL OR (reversal_kind IS NOT DISTINCT FROM 'refund'
                    AND NOT (delivery_method = 'voucher' AND before_voucher_accounts) AND returned_on >= distributed_on));

            ALTER TABLE financial_accounts
                DROP CONSTRAINT financial_accounts_type_check,
                ADD CONSTRAINT financial_accounts_type_check CHECK (CASE type
                    WHEN 'cashbox' THEN num_nonnulls(bank_name, account_number) = 0 AND NOT allows_overdraft
                    WHEN 'bank' THEN true
                    WHEN 'e_wallet' THEN bank_name IS NULL AND NOT allows_overdraft
                    WHEN 'voucher' THEN num_nonnulls(bank_name, account_number) = 0 AND NOT allows_overdraft
                    ELSE false END);
            ALTER TABLE financial_transactions
                DROP CONSTRAINT financial_transactions_method_check,
                ADD CONSTRAINT financial_transactions_method_check CHECK (method IN ('cash', 'bank_transfer', 'e_wallet', 'cheque', 'voucher', 'other'));

            CREATE OR REPLACE FUNCTION match_refunded_vouchers() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                IF (SELECT count(DISTINCT a.type = 'voucher') FROM financial_transactions o
                    JOIN financial_accounts a ON a.tenant_id = o.tenant_id
                        AND a.id IN (o.source_account_id, o.destination_account_id, NEW.source_account_id, NEW.destination_account_id)
                    WHERE o.tenant_id = NEW.tenant_id AND o.id = NEW.reverses_transaction_id) <> 1 THEN
                    RAISE check_violation USING MESSAGE = 'Vouchers come back as vouchers, and money as money.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_transactions_vouchers BEFORE INSERT OR UPDATE ON financial_transactions
                FOR EACH ROW WHEN (NEW.reversal_kind = 'refund') EXECUTE FUNCTION match_refunded_vouchers();
            SQL);
        $this->replaceChecks(withAccounts: true);
    }

    /** Refuses once there is an account for vouchers, and whatever the migration before it refuses, so that a rollback does not stop between them. */
    public function down(): void
    {
        $this->ensureDaysOfReversalsAreKept();
        DB::unprepared(<<<'SQL'
            -- Constraints check every row. A query would see none, because row-level security applies to the owner too.
            ALTER TABLE financial_closings ADD CONSTRAINT financial_closings_none_check CHECK (last_transaction_number IS NULL);
            ALTER TABLE financial_closings DROP CONSTRAINT financial_closings_none_check;
            ALTER TABLE financial_accounts
                DROP CONSTRAINT financial_accounts_type_check,
                ADD CONSTRAINT financial_accounts_type_check CHECK (CASE type
                    WHEN 'cashbox' THEN num_nonnulls(bank_name, account_number) = 0 AND NOT allows_overdraft
                    WHEN 'bank' THEN true
                    WHEN 'e_wallet' THEN bank_name IS NULL AND NOT allows_overdraft
                    ELSE false END);
            ALTER TABLE financial_transactions
                DROP CONSTRAINT financial_transactions_method_check,
                ADD CONSTRAINT financial_transactions_method_check CHECK (method IN ('cash', 'bank_transfer', 'e_wallet', 'cheque', 'other'));
            ALTER TABLE assistance_distributions
                DROP CONSTRAINT assistance_distributions_returned_check,
                ADD CONSTRAINT assistance_distributions_returned_check CHECK (returned_on IS NULL
                    OR (reversal_kind IS NOT DISTINCT FROM 'refund' AND delivery_method <> 'voucher' AND returned_on >= distributed_on));

            DROP TRIGGER financial_transactions_vouchers ON financial_transactions;
            DROP FUNCTION match_refunded_vouchers();
            SQL);
        $this->replaceChecks(withAccounts: false);
        DB::unprepared('ALTER TABLE assistance_distributions DROP COLUMN before_voucher_accounts');
    }

    /** The same check as in the migration before. Row-level security also binds the owner, so tenants are handled one at a time. */
    private function ensureDaysOfReversalsAreKept(): void
    {
        $present = DB::scalar("select current_setting('app.current_tenant_id', true)");

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::select("select set_config('app.current_tenant_id', ?, true)", [$tenantId]);
            DB::unprepared(<<<'SQL'
                DO $$ BEGIN
                    IF EXISTS (SELECT 1 FROM assistance_distributions d JOIN tenants t ON t.id = d.tenant_id
                        WHERE d.reversed_on <> (d.reversed_at AT TIME ZONE t.timezone)::date) THEN
                        RAISE check_violation USING MESSAGE = 'The timezone was changed, so the days of reversals would be lost.';
                    END IF;
                END $$;
                SQL);
        }

        DB::select("select set_config('app.current_tenant_id', ?, true)", [$present ?? '']);
    }

    /** The checks as they were, except for what they say about vouchers. */
    private function replaceChecks(bool $withAccounts): void
    {
        $paid = fn (string $row) => $withAccounts ? "NOT ({$row}.delivery_method = 'voucher' AND {$row}.before_voucher_accounts)" : "({$row}.delivery_method <> 'voucher')";
        $type = $withAccounts ? " WHEN 'voucher' THEN 'voucher'" : '';
        $back = $withAccounts ? <<<'SQL'

                            AND ((SELECT type FROM financial_accounts WHERE tenant_id = NEW.tenant_id AND id = payment.destination_account_id) = 'voucher')
                                = (delivery.delivery_method = 'voucher')
            SQL : '';

        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION check_money_delivery() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE
                setup financial_setups%ROWTYPE;
                replaced assistance_distributions%ROWTYPE;
            BEGIN
                -- A closing or setup waits for deliveries that have begun, and what follows sees its result.
                PERFORM pg_advisory_xact_lock_shared(hashtextextended('financial_closing:' || NEW.tenant_id, 0));
                SELECT * INTO setup FROM financial_setups WHERE tenant_id = NEW.tenant_id;

                IF setup.id IS NULL THEN
                    IF NEW.replaces_distribution_id IS NOT NULL OR NEW.returned_on IS NOT NULL THEN
                        RAISE check_violation USING MESSAGE = 'This is only possible once finance is set up.';
                    END IF;
                ELSIF TG_OP = 'INSERT' THEN
                    IF NEW.replaces_distribution_id IS NOT NULL THEN
                        -- The only way to record a delivery made before the start: instead of a reversed one.
                        SELECT * INTO replaced FROM assistance_distributions WHERE tenant_id = NEW.tenant_id AND id = NEW.replaces_distribution_id;

                        IF (replaced.reversed_at IS NOT NULL AND replaced.distributed_on < setup.starts_on AND NEW.distributed_on < setup.starts_on) IS NOT TRUE THEN
                            RAISE check_violation USING MESSAGE = 'Only a reversed delivery made before the start is replaced, by another one made before it.';
                        END IF;
                    ELSIF NEW.distributed_on <= (SELECT closed_through FROM financial_closings WHERE tenant_id = NEW.tenant_id ORDER BY number DESC LIMIT 1) THEN
                        -- Includes anything dated before the start, because those days stay closed.
                        RAISE check_violation USING MESSAGE = 'The books are closed for this date.';
                    END IF;

                    -- Nothing is paid at the handover, so the right to spend is checked here.
                    IF NEW.delivery_method = 'voucher' AND NOT user_may(NEW.tenant_id, NEW.recorded_by_user_id, 'financial_transactions.record_expense', NEW.branch_id) THEN
                        RAISE check_violation USING MESSAGE = 'This person may not hand out vouchers for money.';
                    END IF;
                ELSIF NEW.reversal_kind IS NULL THEN
                    RAISE check_violation USING MESSAGE = 'Say whether the delivery was recorded wrongly or the money came back.';
                ELSIF NEW.reversed_by_user_id = NEW.recorded_by_user_id THEN
                    RAISE check_violation USING MESSAGE = 'Someone else must reverse a delivery of money.';
                ELSIF NEW.reversal_kind = 'refund' AND {$paid('NEW')} AND NEW.returned_on IS NULL THEN
                    RAISE check_violation USING MESSAGE = 'Say when the money came back.';
                END IF;

                RETURN NEW;
            END $$;

            CREATE OR REPLACE FUNCTION check_assistance_payment() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE
                delivery assistance_distributions%ROWTYPE;
                setup financial_setups%ROWTYPE;
                payment financial_transactions%ROWTYPE;
                undoing financial_transactions%ROWTYPE;
                replacement assistance_distributions%ROWTYPE;
                total numeric;
                is_right boolean;
            BEGIN
                SELECT * INTO delivery FROM assistance_distributions WHERE tenant_id = NEW.tenant_id AND id = (to_jsonb(NEW) ->> TG_ARGV[0])::uuid;

                -- Never pass because it could not be seen, such as from another tenant at commit.
                IF delivery.id IS NULL THEN
                    RAISE check_violation USING MESSAGE = 'The delivery could not be checked.';
                END IF;

                SELECT * INTO setup FROM financial_setups WHERE tenant_id = NEW.tenant_id;
                SELECT * INTO payment FROM financial_transactions WHERE tenant_id = NEW.tenant_id AND assistance_distribution_id = delivery.id
                    AND reverses_transaction_id IS NULL;
                SELECT * INTO undoing FROM financial_transactions WHERE tenant_id = NEW.tenant_id AND assistance_distribution_id = delivery.id
                    AND reverses_transaction_id IS NOT NULL;
                SELECT * INTO replacement FROM assistance_distributions WHERE tenant_id = NEW.tenant_id AND replaces_distribution_id = delivery.id;
                SELECT sum(quantity) INTO total FROM assistance_distribution_items WHERE tenant_id = NEW.tenant_id AND distribution_id = delivery.id;

                -- The category says the type, and only what is posted has someone who posted it.
                -- Goods and vouchers are not paid at the handover.
                IF setup.id IS NULL OR delivery.kind <> 'money' OR NOT {$paid('delivery')} THEN
                    is_right := payment.id IS NULL AND undoing.id IS NULL;
                -- Made before the start: only money that came back after it counts. Older reversals do not say when it did.
                ELSIF delivery.distributed_on < setup.starts_on THEN
                    is_right := CASE WHEN delivery.reversal_kind = 'refund' AND COALESCE(delivery.returned_on, setup.starts_on) >= setup.starts_on
                        THEN payment.amount = total AND payment.transaction_date = COALESCE(delivery.returned_on, payment.transaction_date)
                            AND payment.branch_id = delivery.branch_id AND payment.category_id = setup.refund_category_id{$back}
                            AND payment.recorded_by_user_id = delivery.reversed_by_user_id AND payment.posted_by_user_id = delivery.reversed_by_user_id
                            -- If it did not come back after all, whoever records the delivery again corrects the income, and is someone else.
                            AND CASE WHEN replacement.id IS NULL THEN undoing.id IS NULL
                                ELSE undoing.reversal_kind = 'correction' AND replacement.recorded_by_user_id <> delivery.reversed_by_user_id
                                    AND undoing.recorded_by_user_id = replacement.recorded_by_user_id AND undoing.posted_by_user_id = replacement.recorded_by_user_id END
                        ELSE payment.id IS NULL AND undoing.id IS NULL END;
                ELSE
                    is_right := payment.amount = total AND payment.transaction_date = delivery.distributed_on
                        AND payment.branch_id = delivery.branch_id AND payment.category_id = setup.assistance_category_id AND payment.method = delivery.delivery_method
                        AND payment.recorded_by_user_id = delivery.recorded_by_user_id AND payment.posted_by_user_id = delivery.recorded_by_user_id
                        AND (SELECT type FROM financial_accounts WHERE tenant_id = NEW.tenant_id AND id = payment.source_account_id)
                            = CASE delivery.delivery_method WHEN 'cash' THEN 'cashbox' WHEN 'e_wallet' THEN 'e_wallet'{$type} ELSE 'bank' END
                        AND CASE WHEN delivery.reversed_at IS NULL THEN undoing.id IS NULL
                            ELSE undoing.reversal_kind = delivery.reversal_kind AND undoing.transaction_date = COALESCE(delivery.returned_on, undoing.transaction_date)
                                AND undoing.recorded_by_user_id = delivery.reversed_by_user_id AND undoing.posted_by_user_id = delivery.reversed_by_user_id END;
                END IF;

                IF is_right IS NOT TRUE THEN
                    RAISE check_violation USING MESSAGE = 'A delivery of money and its payment do not match.';
                END IF;

                -- However often it is replaced, never more than was recorded at first.
                IF delivery.replaces_distribution_id IS NOT NULL AND (total <= (
                    WITH RECURSIVE earlier AS (
                        SELECT id, replaces_distribution_id FROM assistance_distributions WHERE tenant_id = NEW.tenant_id AND id = delivery.replaces_distribution_id
                        UNION ALL
                        SELECT d.id, d.replaces_distribution_id FROM assistance_distributions d JOIN earlier e ON d.id = e.replaces_distribution_id WHERE d.tenant_id = NEW.tenant_id
                    )
                    SELECT sum(i.quantity) FROM assistance_distribution_items i JOIN earlier e ON e.id = i.distribution_id
                        WHERE i.tenant_id = NEW.tenant_id AND e.replaces_distribution_id IS NULL
                )) IS NOT TRUE THEN
                    RAISE check_violation USING MESSAGE = 'A replacement is not larger than the delivery recorded at first.';
                END IF;

                RETURN NULL;
            END $$;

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
                    AND {$paid('assistance_distributions')} AND reversed_at IS NULL AND distributed_on >= NEW.starts_on) THEN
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
            SQL);
    }
};
