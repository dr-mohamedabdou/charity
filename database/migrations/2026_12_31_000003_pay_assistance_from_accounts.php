<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Once an organization is set up, a delivery of money and its payment exist together or not at all.
 * Existing deliveries are not touched, and without a setup nothing changes.
 */
return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE financial_transactions
                -- The delivery that this pays, or whose money came back. A reversal names the same one.
                ADD COLUMN assistance_distribution_id uuid,
                ADD CONSTRAINT financial_transactions_distribution_foreign FOREIGN KEY (tenant_id, assistance_distribution_id)
                    REFERENCES assistance_distributions (tenant_id, id) ON DELETE RESTRICT,
                -- A delivery had its two people when it was approved and handed over, and so has its reversal.
                DROP CONSTRAINT financial_transactions_two_people_check,
                ADD CONSTRAINT financial_transactions_two_people_check CHECK ((type = 'income' AND reverses_transaction_id IS NULL)
                    OR posted_by_user_id <> recorded_by_user_id OR assistance_distribution_id IS NOT NULL);
            CREATE UNIQUE INDEX uq_financial_transaction_distribution ON financial_transactions (tenant_id, assistance_distribution_id)
                WHERE reverses_transaction_id IS NULL;

            ALTER TABLE assistance_distributions
                -- Recorded wrongly, or the money really came back.
                ADD COLUMN reversal_kind varchar(20),
                ADD CONSTRAINT assistance_distributions_reversal_kind_check CHECK (reversal_kind IS NULL
                    OR (reversal_kind IN ('correction', 'refund') AND kind = 'money' AND reversed_at IS NOT NULL)),
                -- As before, and cheques.
                DROP CONSTRAINT assistance_distributions_delivery_method_check,
                ADD CONSTRAINT assistance_distributions_delivery_method_check CHECK (delivery_method IN
                    ('cash', 'bank_transfer', 'e_wallet', 'cheque', 'voucher', 'collection', 'home_delivery', 'other')),
                DROP CONSTRAINT assistance_distributions_kind_check,
                ADD CONSTRAINT assistance_distributions_kind_check CHECK (CASE kind
                    WHEN 'money' THEN delivery_method IN ('cash', 'bank_transfer', 'e_wallet', 'cheque', 'voucher', 'other')
                    WHEN 'in_kind' THEN delivery_method IN ('voucher', 'collection', 'home_delivery', 'other')
                    ELSE false END);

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
            CREATE TRIGGER assistance_distributions_money BEFORE INSERT ON assistance_distributions
                FOR EACH ROW WHEN (NEW.kind = 'money') EXECUTE FUNCTION check_money_delivery();
            CREATE TRIGGER assistance_distributions_money_back BEFORE UPDATE ON assistance_distributions
                FOR EACH ROW WHEN (NEW.kind = 'money' AND OLD.reversed_at IS NULL AND NEW.reversed_at IS NOT NULL) EXECUTE FUNCTION check_money_delivery();
            CREATE TRIGGER assistance_distributions_isolation BEFORE INSERT OR UPDATE ON assistance_distributions
                FOR EACH ROW WHEN (NEW.kind = 'money') EXECUTE FUNCTION require_read_committed();

            CREATE OR REPLACE FUNCTION match_reversed_delivery() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                IF NEW.assistance_distribution_id IS DISTINCT FROM (SELECT assistance_distribution_id FROM financial_transactions
                    WHERE tenant_id = NEW.tenant_id AND id = NEW.reverses_transaction_id) THEN
                    RAISE check_violation USING MESSAGE = 'The payment of a delivery is reversed with the delivery.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_transactions_delivery BEFORE INSERT ON financial_transactions
                FOR EACH ROW WHEN (NEW.reverses_transaction_id IS NOT NULL) EXECUTE FUNCTION match_reversed_delivery();

            -- Compares a delivery with its payment when everything is saved, whichever of them changed.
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
            CREATE CONSTRAINT TRIGGER assistance_distributions_payment AFTER INSERT OR UPDATE ON assistance_distributions
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_assistance_payment('id');
            CREATE CONSTRAINT TRIGGER assistance_distribution_items_payment AFTER INSERT ON assistance_distribution_items
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_assistance_payment('distribution_id');
            CREATE CONSTRAINT TRIGGER financial_transactions_payment AFTER INSERT OR UPDATE ON financial_transactions
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.assistance_distribution_id IS NOT NULL)
                EXECUTE FUNCTION check_assistance_payment('assistance_distribution_id');

            -- An active user with a permission from an active role, in the branch or, for none, in the whole organization.
            CREATE OR REPLACE FUNCTION user_may(tenant uuid, person uuid, permission text, branch uuid) RETURNS boolean
                LANGUAGE sql SET search_path = public, pg_temp AS $$
                SELECT EXISTS (SELECT 1 FROM users u WHERE u.tenant_id = tenant AND u.id = person AND u.is_active
                    AND (u.organization_wide_access OR EXISTS (SELECT 1 FROM user_branch_access a WHERE a.tenant_id = tenant AND a.user_id = person AND a.branch_id = branch))
                    AND EXISTS (SELECT 1 FROM user_roles ur
                        JOIN roles r ON r.tenant_id = ur.tenant_id AND r.id = ur.role_id AND r.is_active
                        JOIN role_permissions rp ON rp.tenant_id = r.tenant_id AND rp.role_id = r.id
                        JOIN permissions p ON p.id = rp.permission_id AND p.code = permission
                        WHERE ur.tenant_id = tenant AND ur.user_id = person))
            $$;

            -- Whoever posts it alone must have the right to deliver, and to use the account.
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
            CREATE TRIGGER financial_transactions_payer AFTER UPDATE ON financial_transactions
                FOR EACH ROW WHEN (NEW.status = 'posted' AND NEW.assistance_distribution_id IS NOT NULL) EXECUTE FUNCTION check_assistance_payer();
            SQL);

        $role = $this->runtimeRole();

        DB::unprepared(<<<SQL
            GRANT INSERT (assistance_distribution_id) ON financial_transactions TO {$role};
            GRANT UPDATE (reversal_kind) ON assistance_distributions TO {$role};
            SQL);
    }

    /** Only while no organization is set up, and nothing was paid, reversed or delivered in the new ways. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            -- Constraints check every row. A query would see none, because row-level security applies to the owner too.
            -- A setup would refuse the next step back, and leave deliveries of money without payments.
            ALTER TABLE financial_setups ADD CONSTRAINT financial_setups_none_check CHECK (false);
            ALTER TABLE financial_setups DROP CONSTRAINT financial_setups_none_check;
            ALTER TABLE financial_transactions ADD CONSTRAINT financial_transactions_no_deliveries_check CHECK (assistance_distribution_id IS NULL);
            ALTER TABLE assistance_distributions ADD CONSTRAINT assistance_distributions_no_reversal_kind_check CHECK (reversal_kind IS NULL);
            DROP TRIGGER financial_transactions_payer ON financial_transactions;
            DROP TRIGGER financial_transactions_payment ON financial_transactions;
            DROP TRIGGER financial_transactions_delivery ON financial_transactions;
            DROP TRIGGER assistance_distribution_items_payment ON assistance_distribution_items;
            DROP TRIGGER assistance_distributions_payment ON assistance_distributions;
            DROP TRIGGER assistance_distributions_isolation ON assistance_distributions;
            DROP TRIGGER assistance_distributions_money_back ON assistance_distributions;
            DROP TRIGGER assistance_distributions_money ON assistance_distributions;
            DROP FUNCTION check_assistance_payer(), user_may(uuid, uuid, text, uuid), check_assistance_payment(), match_reversed_delivery(), check_money_delivery();
            DROP INDEX uq_financial_transaction_distribution;
            ALTER TABLE financial_transactions
                DROP CONSTRAINT financial_transactions_no_deliveries_check,
                DROP CONSTRAINT financial_transactions_distribution_foreign,
                DROP CONSTRAINT financial_transactions_two_people_check,
                DROP COLUMN assistance_distribution_id,
                ADD CONSTRAINT financial_transactions_two_people_check CHECK ((type = 'income' AND reverses_transaction_id IS NULL)
                    OR posted_by_user_id <> recorded_by_user_id);
            ALTER TABLE assistance_distributions
                DROP CONSTRAINT assistance_distributions_no_reversal_kind_check,
                DROP CONSTRAINT assistance_distributions_reversal_kind_check,
                DROP COLUMN reversal_kind,
                DROP CONSTRAINT assistance_distributions_delivery_method_check,
                ADD CONSTRAINT assistance_distributions_delivery_method_check CHECK (delivery_method IN
                    ('cash', 'bank_transfer', 'e_wallet', 'voucher', 'collection', 'home_delivery', 'other')),
                DROP CONSTRAINT assistance_distributions_kind_check,
                ADD CONSTRAINT assistance_distributions_kind_check CHECK (CASE kind
                    WHEN 'money' THEN delivery_method IN ('cash', 'bank_transfer', 'e_wallet', 'voucher', 'other')
                    WHEN 'in_kind' THEN delivery_method IN ('voucher', 'collection', 'home_delivery', 'other')
                    ELSE false END);
            SQL);
    }
};
