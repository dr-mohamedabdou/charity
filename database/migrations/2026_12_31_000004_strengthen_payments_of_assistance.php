<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Results of the review of payments: deliveries made before the start can be recorded again after a mistake,
 * nothing but corrections is posted before the setup, and vouchers and the category of assistance are controlled.
 * Existing rows are not touched.
 */
return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE assistance_distributions
                -- The reversed delivery, made before the start of finance, that this one is recorded instead of.
                ADD COLUMN replaces_distribution_id uuid,
                -- The day the money of a refund came back.
                ADD COLUMN returned_on date,
                ADD CONSTRAINT assistance_distributions_replaces_foreign FOREIGN KEY (tenant_id, replaces_distribution_id, assistance_request_id)
                    REFERENCES assistance_distributions (tenant_id, id, assistance_request_id) ON DELETE RESTRICT,
                ADD CONSTRAINT assistance_distributions_replaces_check CHECK (replaces_distribution_id IS NULL OR kind = 'money'),
                ADD CONSTRAINT assistance_distributions_returned_check CHECK (returned_on IS NULL
                    OR (reversal_kind IS NOT DISTINCT FROM 'refund' AND delivery_method <> 'voucher' AND returned_on >= distributed_on));
            CREATE UNIQUE INDEX uq_distribution_replaces ON assistance_distributions (tenant_id, replaces_distribution_id);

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
                ELSIF NEW.reversal_kind = 'refund' AND NEW.delivery_method <> 'voucher' AND NEW.returned_on IS NULL THEN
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
                IF setup.id IS NULL OR delivery.kind <> 'money' OR delivery.delivery_method = 'voucher' THEN
                    is_right := payment.id IS NULL AND undoing.id IS NULL;
                -- Made before the start: only money that came back after it counts. Older reversals do not say when it did.
                ELSIF delivery.distributed_on < setup.starts_on THEN
                    is_right := CASE WHEN delivery.reversal_kind = 'refund' AND COALESCE(delivery.returned_on, setup.starts_on) >= setup.starts_on
                        THEN payment.amount = total AND payment.transaction_date = COALESCE(delivery.returned_on, payment.transaction_date)
                            AND payment.branch_id = delivery.branch_id AND payment.category_id = setup.refund_category_id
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
                            = CASE delivery.delivery_method WHEN 'cash' THEN 'cashbox' WHEN 'e_wallet' THEN 'e_wallet' ELSE 'bank' END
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
            -- A replacement also changes what is right for the delivery that it replaces.
            CREATE CONSTRAINT TRIGGER assistance_distributions_replaced AFTER INSERT ON assistance_distributions
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.replaces_distribution_id IS NOT NULL)
                EXECUTE FUNCTION check_assistance_payment('replaces_distribution_id');

            CREATE OR REPLACE FUNCTION check_assistance_payer() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE
                account financial_accounts%ROWTYPE;
                is_payment boolean := NEW.type = 'expense' AND NEW.reverses_transaction_id IS NULL;
                -- Income is only corrected while the delivery is recorded again.
                is_delivery boolean := is_payment OR (NEW.type = 'income' AND NEW.reverses_transaction_id IS NOT NULL);
                subject_branch uuid;
            BEGIN
                SELECT * INTO account FROM financial_accounts WHERE tenant_id = NEW.tenant_id AND id = COALESCE(NEW.source_account_id, NEW.destination_account_id);
                -- Where the family or beneficiary is now, as for all work on a request.
                SELECT COALESCE(f.branch_id, b.branch_id) INTO subject_branch FROM assistance_distributions d
                    JOIN assistance_requests r ON r.tenant_id = d.tenant_id AND r.id = d.assistance_request_id
                    LEFT JOIN families f ON f.tenant_id = r.tenant_id AND f.id = r.family_id
                    LEFT JOIN beneficiaries b ON b.tenant_id = r.tenant_id AND b.id = r.beneficiary_id
                    WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.assistance_distribution_id;

                IF (user_may(NEW.tenant_id, NEW.posted_by_user_id, CASE WHEN is_delivery THEN 'assistance_distributions.record' ELSE 'assistance_distributions.reverse' END, subject_branch)
                    AND user_may(NEW.tenant_id, NEW.posted_by_user_id, CASE WHEN is_payment THEN 'financial_transactions.record_expense' ELSE 'financial_transactions.reverse' END, account.branch_id)
                    AND (user_may(NEW.tenant_id, NEW.posted_by_user_id, 'financial_accounts.oversee', account.branch_id)
                        OR EXISTS (SELECT 1 FROM financial_account_assignments WHERE tenant_id = NEW.tenant_id AND financial_account_id = account.id
                            AND user_id = NEW.posted_by_user_id AND ended_at IS NULL))) IS NOT TRUE THEN
                    RAISE check_violation USING MESSAGE = 'This person may not pay or take back this assistance from this account.';
                END IF;

                RETURN NULL;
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

                    IF NEW.type = 'opening_balance' AND NEW.reverses_transaction_id IS NULL AND EXISTS (SELECT 1 FROM financial_transactions t
                        WHERE t.tenant_id = NEW.tenant_id AND account.id IN (t.source_account_id, t.destination_account_id)
                        AND t.type <> 'opening_balance' AND t.status = 'posted' AND t.transaction_date < NEW.transaction_date
                        -- A mistake and its correction, both before the opening balance, add up to nothing.
                        AND t.reversal_kind IS DISTINCT FROM 'correction'
                        AND NOT EXISTS (SELECT 1 FROM financial_transactions r WHERE r.tenant_id = t.tenant_id AND r.reverses_transaction_id = t.id
                            AND r.status = 'posted' AND r.reversal_kind = 'correction' AND r.transaction_date < NEW.transaction_date)) THEN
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

            CREATE OR REPLACE FUNCTION require_cheque_number() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                RAISE check_violation USING MESSAGE = 'A cheque has a number.';
            END $$;
            -- Not a constraint, because older cheques may have none and can still be reversed.
            CREATE TRIGGER assistance_distributions_cheque BEFORE INSERT ON assistance_distributions
                FOR EACH ROW WHEN (NEW.delivery_method = 'cheque' AND COALESCE(btrim(NEW.payment_reference), '') = '') EXECUTE FUNCTION require_cheque_number();

            CREATE OR REPLACE FUNCTION check_finance_is_set_up() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE setup financial_setups%ROWTYPE;
            BEGIN
                -- A setup waits for postings that have begun, and what follows sees its result.
                PERFORM pg_advisory_xact_lock_shared(hashtextextended('financial_closing:' || NEW.tenant_id, 0));
                SELECT * INTO setup FROM financial_setups WHERE tenant_id = NEW.tenant_id;

                IF setup.id IS NULL THEN
                    -- Mistakes that were posted earlier could otherwise prevent any setup.
                    IF NEW.reversal_kind IS DISTINCT FROM 'correction' THEN
                        RAISE check_violation USING MESSAGE = 'Before finance is set up, only corrections are posted.';
                    END IF;
                ELSIF NEW.category_id = setup.assistance_category_id AND NEW.reverses_transaction_id IS NULL AND NEW.assistance_distribution_id IS NULL THEN
                    RAISE check_violation USING MESSAGE = 'Only deliveries of assistance use this category.';
                END IF;

                RETURN NULL;
            END $$;
            CREATE TRIGGER financial_transactions_setup AFTER UPDATE ON financial_transactions
                FOR EACH ROW WHEN (NEW.status = 'posted') EXECUTE FUNCTION check_finance_is_set_up();
            SQL);

        $role = $this->runtimeRole();

        DB::unprepared(<<<SQL
            GRANT INSERT (replaces_distribution_id), UPDATE (returned_on) ON assistance_distributions TO {$role};
            SQL);
    }

    /** Refuses whatever the two migrations before it refuse as well, so that a rollback does not stop halfway. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            -- Constraints check every row. A query would see none, because row-level security applies to the owner too.
            ALTER TABLE financial_setups ADD CONSTRAINT financial_setups_none_check CHECK (false);
            ALTER TABLE financial_setups DROP CONSTRAINT financial_setups_none_check;
            ALTER TABLE assistance_distributions ADD CONSTRAINT assistance_distributions_as_before_check CHECK (reversal_kind IS NULL AND delivery_method <> 'cheque');
            ALTER TABLE assistance_distributions DROP CONSTRAINT assistance_distributions_as_before_check;

            DROP TRIGGER financial_transactions_setup ON financial_transactions;
            DROP TRIGGER assistance_distributions_cheque ON assistance_distributions;
            DROP TRIGGER assistance_distributions_replaced ON assistance_distributions;
            DROP FUNCTION check_finance_is_set_up(), require_cheque_number();
            DROP INDEX uq_distribution_replaces;
            ALTER TABLE assistance_distributions
                DROP CONSTRAINT assistance_distributions_returned_check,
                DROP CONSTRAINT assistance_distributions_replaces_check,
                DROP CONSTRAINT assistance_distributions_replaces_foreign,
                DROP COLUMN returned_on,
                DROP COLUMN replaces_distribution_id;

            -- The functions as they were.
            CREATE OR REPLACE FUNCTION check_money_delivery() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                -- A closing or setup waits for deliveries that have begun, and what follows sees its result.
                PERFORM pg_advisory_xact_lock_shared(hashtextextended('financial_closing:' || NEW.tenant_id, 0));

                IF NOT EXISTS (SELECT 1 FROM financial_setups WHERE tenant_id = NEW.tenant_id) THEN
                    RETURN NEW;
                ELSIF TG_OP = 'INSERT' THEN
                    -- Also refuses anything dated before the start, because those days stay closed.
                    IF NEW.distributed_on <= (SELECT closed_through FROM financial_closings WHERE tenant_id = NEW.tenant_id ORDER BY number DESC LIMIT 1) THEN
                        RAISE check_violation USING MESSAGE = 'The books are closed for this date.';
                    END IF;
                ELSIF NEW.reversal_kind IS NULL THEN
                    RAISE check_violation USING MESSAGE = 'Say whether the delivery was recorded wrongly or the money came back.';
                ELSIF NEW.reversed_by_user_id = NEW.recorded_by_user_id THEN
                    RAISE check_violation USING MESSAGE = 'Someone else must reverse a delivery of money.';
                END IF;

                RETURN NEW;
            END $$;

            CREATE OR REPLACE FUNCTION check_assistance_payment() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE
                delivery assistance_distributions%ROWTYPE;
                setup financial_setups%ROWTYPE;
                payment financial_transactions%ROWTYPE;
                undoing financial_transactions%ROWTYPE;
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
                SELECT sum(quantity) INTO total FROM assistance_distribution_items WHERE tenant_id = NEW.tenant_id AND distribution_id = delivery.id;

                -- The category says the type, and only what is posted has someone who posted it.
                -- Goods and vouchers are not paid at the handover.
                IF setup.id IS NULL OR delivery.kind <> 'money' OR delivery.delivery_method = 'voucher' THEN
                    is_right := payment.id IS NULL AND undoing.id IS NULL;
                -- Made before the start: only money that really came back counts.
                ELSIF delivery.distributed_on < setup.starts_on THEN
                    is_right := undoing.id IS NULL AND CASE WHEN delivery.reversal_kind = 'refund'
                        THEN payment.amount = total
                            AND payment.branch_id = delivery.branch_id AND payment.category_id = setup.refund_category_id
                            AND payment.recorded_by_user_id = delivery.reversed_by_user_id AND payment.posted_by_user_id = delivery.reversed_by_user_id
                        ELSE payment.id IS NULL END;
                ELSE
                    is_right := payment.amount = total AND payment.transaction_date = delivery.distributed_on
                        AND payment.branch_id = delivery.branch_id AND payment.category_id = setup.assistance_category_id AND payment.method = delivery.delivery_method
                        AND payment.recorded_by_user_id = delivery.recorded_by_user_id AND payment.posted_by_user_id = delivery.recorded_by_user_id
                        AND (SELECT type FROM financial_accounts WHERE tenant_id = NEW.tenant_id AND id = payment.source_account_id)
                            = CASE delivery.delivery_method WHEN 'cash' THEN 'cashbox' WHEN 'e_wallet' THEN 'e_wallet' ELSE 'bank' END
                        AND CASE WHEN delivery.reversed_at IS NULL THEN undoing.id IS NULL
                            ELSE undoing.reversal_kind = delivery.reversal_kind
                                AND undoing.recorded_by_user_id = delivery.reversed_by_user_id AND undoing.posted_by_user_id = delivery.reversed_by_user_id END;
                END IF;

                IF is_right IS NOT TRUE THEN
                    RAISE check_violation USING MESSAGE = 'A delivery of money and its payment do not match.';
                END IF;

                RETURN NULL;
            END $$;

            CREATE OR REPLACE FUNCTION check_assistance_payer() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE
                account financial_accounts%ROWTYPE;
                is_payment boolean := NEW.type = 'expense' AND NEW.reverses_transaction_id IS NULL;
                subject_branch uuid;
            BEGIN
                SELECT * INTO account FROM financial_accounts WHERE tenant_id = NEW.tenant_id AND id = COALESCE(NEW.source_account_id, NEW.destination_account_id);
                -- Where the family or beneficiary is now, as for all work on a request.
                SELECT COALESCE(f.branch_id, b.branch_id) INTO subject_branch FROM assistance_distributions d
                    JOIN assistance_requests r ON r.tenant_id = d.tenant_id AND r.id = d.assistance_request_id
                    LEFT JOIN families f ON f.tenant_id = r.tenant_id AND f.id = r.family_id
                    LEFT JOIN beneficiaries b ON b.tenant_id = r.tenant_id AND b.id = r.beneficiary_id
                    WHERE d.tenant_id = NEW.tenant_id AND d.id = NEW.assistance_distribution_id;

                IF (user_may(NEW.tenant_id, NEW.posted_by_user_id, CASE WHEN is_payment THEN 'assistance_distributions.record' ELSE 'assistance_distributions.reverse' END, subject_branch)
                    AND user_may(NEW.tenant_id, NEW.posted_by_user_id, CASE WHEN is_payment THEN 'financial_transactions.record_expense' ELSE 'financial_transactions.reverse' END, account.branch_id)
                    AND (user_may(NEW.tenant_id, NEW.posted_by_user_id, 'financial_accounts.oversee', account.branch_id)
                        OR EXISTS (SELECT 1 FROM financial_account_assignments WHERE tenant_id = NEW.tenant_id AND financial_account_id = account.id
                            AND user_id = NEW.posted_by_user_id AND ended_at IS NULL))) IS NOT TRUE THEN
                    RAISE check_violation USING MESSAGE = 'This person may not pay or take back this assistance from this account.';
                END IF;

                RETURN NULL;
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
            SQL);
    }
};
