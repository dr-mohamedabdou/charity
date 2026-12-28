<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * People decide whether a document is evidence for its transaction, each organization sets where one is needed,
 * and PostgreSQL checks it when a transaction is posted.
 */
return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE financial_document_decisions (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                document_id uuid NOT NULL,
                decision varchar(20) NOT NULL,
                -- Of the transaction, as the person saw it.
                transaction_version integer NOT NULL,
                reason text,
                decided_by_user_id uuid NOT NULL,
                -- Given by the trigger, later than the one before, so that the latest is certain.
                created_at timestamptz NOT NULL,
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, decided_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT financial_document_decisions_decision_check CHECK (decision IN ('accepted', 'rejected', 'withdrawn')),
                CONSTRAINT financial_document_decisions_reason_check CHECK (decision = 'accepted' OR COALESCE(btrim(reason), '') <> '')
            );
            CREATE UNIQUE INDEX uq_financial_document_decision ON financial_document_decisions (tenant_id, document_id, created_at);

            CREATE TABLE financial_document_rules (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                -- Given by the trigger. For the same kind and amount, the latest counts.
                number integer NOT NULL,
                kind varchar(20) NOT NULL,
                amount_from numeric(14, 2) NOT NULL,
                mode varchar(20) NOT NULL,
                created_by_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL,
                UNIQUE (tenant_id, id),
                CONSTRAINT uq_financial_document_rule_number UNIQUE (tenant_id, number),
                FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT financial_document_rules_amount_check CHECK (amount_from >= 0 AND amount_from <> 'NaN'),
                CONSTRAINT financial_document_rules_mode_check CHECK (CASE
                    WHEN kind IN ('income', 'expense', 'transfer', 'opening_balance') THEN mode IN ('none', 'follow_up', 'before_posting')
                    -- The money has changed hands already. Refusing to record that would make the books wrong.
                    WHEN kind IN ('refund', 'assistance') THEN mode IN ('none', 'follow_up')
                    ELSE false END)
            );
            CREATE INDEX financial_document_rules_kind_index ON financial_document_rules (tenant_id, kind, amount_from DESC, number DESC);

            -- What was asked for when a transaction was posted. Without a row, no rule applied.
            CREATE TABLE financial_evidence_checks (
                financial_transaction_id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                rule_id uuid NOT NULL,
                mode varchar(20) NOT NULL,
                is_met boolean NOT NULL,
                created_at timestamptz NOT NULL,
                FOREIGN KEY (tenant_id, financial_transaction_id) REFERENCES financial_transactions (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, rule_id) REFERENCES financial_document_rules (tenant_id, id) ON DELETE RESTRICT
            );
            CREATE INDEX financial_evidence_checks_needed_index ON financial_evidence_checks (tenant_id, financial_transaction_id) WHERE mode <> 'none';

            -- The one definition of what counts as evidence. All views use the reader's own rights, so row-level security applies.
            CREATE VIEW document_evidence WITH (security_invoker = true) AS
                SELECT l.tenant_id, l.document_id, l.financial_transaction_id, d.decision, d.reason, d.decided_by_user_id, d.created_at AS decided_at,
                    -- The latest decision, for the transaction as it is now, and a file that can still be looked at.
                    COALESCE(d.decision = 'accepted' AND d.transaction_version = t.version
                        AND (SELECT s.state FROM document_states s WHERE s.tenant_id = l.tenant_id AND s.document_id = l.document_id) = 'clean', false) AS counts
                FROM financial_transaction_documents l
                JOIN financial_transactions t ON t.tenant_id = l.tenant_id AND t.id = l.financial_transaction_id
                LEFT JOIN LATERAL (SELECT * FROM financial_document_decisions x WHERE x.tenant_id = l.tenant_id AND x.document_id = l.document_id
                    ORDER BY x.created_at DESC LIMIT 1) d ON true;

            -- The rule for each transaction at this moment: the highest amount that it reaches.
            CREATE VIEW financial_transaction_requirements WITH (security_invoker = true) AS
                SELECT k.tenant_id, k.financial_transaction_id, k.kind, r.id AS rule_id, COALESCE(r.mode, 'none') AS mode
                FROM (SELECT tenant_id, id AS financial_transaction_id, amount, CASE
                        -- Its written reason explains it.
                        WHEN reversal_kind = 'correction' THEN NULL
                        -- Also for a delivery from before finance was set up, which has no payment to reverse.
                        WHEN reversal_kind = 'refund' OR (assistance_distribution_id IS NOT NULL AND type = 'income') THEN 'refund'
                        WHEN assistance_distribution_id IS NOT NULL THEN 'assistance'
                        ELSE type END AS kind
                    FROM financial_transactions) k
                LEFT JOIN LATERAL (SELECT * FROM financial_document_rules x WHERE x.tenant_id = k.tenant_id AND x.kind = k.kind AND x.amount_from <= k.amount
                    ORDER BY x.amount_from DESC, x.number DESC LIMIT 1) r ON true;

            CREATE OR REPLACE FUNCTION check_document_decision() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE
                subject financial_transactions%ROWTYPE;
                present varchar;
                transaction_id uuid := (SELECT financial_transaction_id FROM financial_transaction_documents WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id);
            BEGIN
                -- A draft is neither edited nor posted meanwhile. Once posted it cannot be locked, but does not change either.
                PERFORM 1 FROM financial_transactions WHERE tenant_id = NEW.tenant_id AND id = transaction_id FOR UPDATE;
                PERFORM pg_advisory_xact_lock(hashtextextended('financial_document_decisions:' || NEW.document_id, 0));
                -- What follows sees what others did before.
                SELECT * INTO subject FROM financial_transactions WHERE tenant_id = NEW.tenant_id AND id = transaction_id;
                SELECT decision INTO present FROM document_evidence WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id;
                NEW.created_at := GREATEST(clock_timestamp(), (SELECT max(created_at) + interval '1 microsecond' FROM financial_document_decisions
                    WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id));

                IF subject.id IS NULL OR subject.status = 'cancelled' THEN
                    RAISE check_violation USING MESSAGE = 'The document must belong to a transaction that was not cancelled.';
                ELSIF NEW.transaction_version <> subject.version THEN
                    RAISE check_violation USING MESSAGE = 'The transaction was changed since.';
                ELSIF NEW.decided_by_user_id = subject.recorded_by_user_id OR EXISTS (SELECT 1 FROM documents
                    WHERE tenant_id = NEW.tenant_id AND id = NEW.document_id AND uploaded_by_user_id = NEW.decided_by_user_id) THEN
                    RAISE check_violation USING MESSAGE = 'Someone decides who neither uploaded the document nor recorded the transaction.';
                ELSIF present = 'withdrawn' THEN
                    RAISE check_violation USING MESSAGE = 'A withdrawn document does not count again.';
                ELSIF NEW.decision = 'withdrawn' THEN
                    IF subject.status <> 'posted' OR present IS DISTINCT FROM 'accepted' THEN
                        RAISE check_violation USING MESSAGE = 'Only accepted evidence of a posted transaction is withdrawn.';
                    END IF;
                ELSIF NEW.decision = 'rejected' THEN
                    IF present = 'rejected' OR (present = 'accepted' AND subject.status = 'posted') THEN
                        RAISE check_violation USING MESSAGE = 'The document is rejected already, or must be withdrawn.';
                    END IF;
                ELSIF (SELECT state FROM document_states WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id) <> 'clean' THEN
                    RAISE check_violation USING MESSAGE = 'Only a clean document can be accepted.';
                ELSIF EXISTS (SELECT 1 FROM document_evidence WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id AND counts) THEN
                    RAISE check_violation USING MESSAGE = 'The document is accepted already.';
                END IF;

                -- One account of the transaction must allow it.
                IF NOT EXISTS (SELECT 1 FROM financial_accounts a WHERE a.tenant_id = NEW.tenant_id AND a.id IN (subject.source_account_id, subject.destination_account_id)
                    AND user_may(NEW.tenant_id, NEW.decided_by_user_id, 'financial_documents.accept', a.branch_id)
                    AND user_may(NEW.tenant_id, NEW.decided_by_user_id, 'financial_documents.view', a.branch_id)
                    AND user_may(NEW.tenant_id, NEW.decided_by_user_id, 'financial_transactions.view', a.branch_id)
                    AND (user_may(NEW.tenant_id, NEW.decided_by_user_id, 'financial_documents.view_sensitive', a.branch_id)
                        OR NOT (SELECT is_sensitive FROM document_sensitivity WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id))
                    AND (user_may(NEW.tenant_id, NEW.decided_by_user_id, 'financial_accounts.oversee', a.branch_id)
                        OR EXISTS (SELECT 1 FROM financial_account_assignments s WHERE s.tenant_id = NEW.tenant_id AND s.financial_account_id = a.id
                            AND s.user_id = NEW.decided_by_user_id AND s.ended_at IS NULL))) THEN
                    RAISE check_violation USING MESSAGE = 'This person may not decide on this document.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_document_decisions_check BEFORE INSERT ON financial_document_decisions
                FOR EACH ROW EXECUTE FUNCTION check_document_decision();
            CREATE TRIGGER financial_document_decisions_isolation BEFORE INSERT ON financial_document_decisions
                FOR EACH ROW EXECUTE FUNCTION require_read_committed();

            CREATE OR REPLACE FUNCTION number_document_rule() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                -- Waits for postings that have begun, and makes later ones wait.
                PERFORM pg_advisory_xact_lock(hashtextextended('financial_document_rules:' || NEW.tenant_id, 0));
                NEW.number := COALESCE((SELECT max(number) FROM financial_document_rules WHERE tenant_id = NEW.tenant_id), 0) + 1;
                NEW.created_at := clock_timestamp();

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_document_rules_number BEFORE INSERT ON financial_document_rules
                FOR EACH ROW EXECUTE FUNCTION number_document_rule();
            CREATE TRIGGER financial_document_rules_isolation BEFORE INSERT ON financial_document_rules
                FOR EACH ROW EXECUTE FUNCTION require_read_committed();

            -- Works everything out itself, so that nothing else can be written there.
            CREATE OR REPLACE FUNCTION fill_evidence_check() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE requirement financial_transaction_requirements%ROWTYPE;
            BEGIN
                IF pg_trigger_depth() < 2 THEN
                    RAISE check_violation USING MESSAGE = 'Evidence is checked when a transaction is posted, and only then.';
                END IF;

                SELECT * INTO requirement FROM financial_transaction_requirements WHERE tenant_id = NEW.tenant_id AND financial_transaction_id = NEW.financial_transaction_id;

                -- Never pass because it could not be seen.
                IF NOT FOUND THEN
                    RAISE check_violation USING MESSAGE = 'The evidence could not be checked.';
                ELSIF requirement.rule_id IS NULL THEN
                    RETURN NULL;
                END IF;

                NEW.rule_id := requirement.rule_id;
                NEW.mode := requirement.mode;
                NEW.is_met := EXISTS (SELECT 1 FROM document_evidence WHERE tenant_id = NEW.tenant_id AND financial_transaction_id = NEW.financial_transaction_id AND counts);
                NEW.created_at := clock_timestamp();

                IF NEW.mode = 'before_posting' AND NOT NEW.is_met THEN
                    RAISE check_violation USING MESSAGE = 'This needs an accepted document before it is posted.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_evidence_checks_fill BEFORE INSERT ON financial_evidence_checks
                FOR EACH ROW EXECUTE FUNCTION fill_evidence_check();

            CREATE OR REPLACE FUNCTION check_financial_evidence() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                -- Postings do not wait for each other here, only for a change of the rules. What follows sees its result.
                PERFORM pg_advisory_xact_lock_shared(hashtextextended('financial_document_rules:' || NEW.tenant_id, 0));
                INSERT INTO financial_evidence_checks (tenant_id, financial_transaction_id) VALUES (NEW.tenant_id, NEW.id);

                RETURN NULL;
            END $$;
            CREATE TRIGGER financial_transactions_evidence AFTER UPDATE ON financial_transactions
                FOR EACH ROW WHEN (NEW.status = 'posted') EXECUTE FUNCTION check_financial_evidence();

            -- An acceptance names the version. So a draft must not change without a new one.
            CREATE OR REPLACE FUNCTION require_new_version() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                IF NEW.version < OLD.version OR (NEW.version = OLD.version AND to_jsonb(NEW) - 'updated_at' <> to_jsonb(OLD) - 'updated_at') THEN
                    RAISE check_violation USING MESSAGE = 'A changed draft gets a new version.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_transactions_version BEFORE UPDATE ON financial_transactions
                FOR EACH ROW WHEN (OLD.status = 'draft' AND NEW.status = 'draft') EXECUTE FUNCTION require_new_version();

            -- Files that nobody can ever open do not take the place of evidence, but cannot be piled up either.
            CREATE OR REPLACE FUNCTION check_transaction_documents() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                -- Counts one after the other. A posted transaction itself cannot be locked by the runtime role.
                PERFORM pg_advisory_xact_lock(hashtextextended('financial_documents:' || NEW.financial_transaction_id, 0));

                IF (SELECT count(*) >= 30 OR count(*) FILTER (WHERE s.state NOT IN ('infected', 'unscannable')) >= 10
                    FROM financial_transaction_documents l JOIN document_states s ON s.tenant_id = l.tenant_id AND s.document_id = l.document_id
                    WHERE l.tenant_id = NEW.tenant_id AND l.financial_transaction_id = NEW.financial_transaction_id) THEN
                    RAISE check_violation USING MESSAGE = 'A transaction has at most ten documents, and 30 with those that cannot be used.';
                END IF;

                RETURN NEW;
            END $$;
            SQL);

        $this->secureTenantTable('financial_document_decisions', 'SELECT, INSERT (id, tenant_id, document_id, decision, transaction_version, reason, decided_by_user_id)');
        $this->secureTenantTable('financial_document_rules', 'SELECT, INSERT (id, tenant_id, kind, amount_from, mode, created_by_user_id)');
        $this->secureTenantTable('financial_evidence_checks', 'SELECT, INSERT (tenant_id, financial_transaction_id)');
        DB::unprepared("GRANT SELECT ON document_evidence, financial_transaction_requirements TO {$this->runtimeRole()};");
    }

    /** Only while there are no decisions and rules. Refuses whatever the migration before it refuses, so that a rollback does not stop between them. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            -- A constraint checks every row. A query would see none, because row-level security applies to the owner too.
            ALTER TABLE financial_document_decisions ADD CONSTRAINT financial_document_decisions_none_check CHECK (false);
            ALTER TABLE financial_document_rules ADD CONSTRAINT financial_document_rules_none_check CHECK (false);
            DROP TRIGGER financial_transactions_version ON financial_transactions;
            DROP TRIGGER financial_transactions_evidence ON financial_transactions;
            DROP VIEW financial_transaction_requirements, document_evidence;
            DROP TABLE financial_evidence_checks, financial_document_rules, financial_document_decisions;
            DROP FUNCTION require_new_version(), check_financial_evidence(), fill_evidence_check(), number_document_rule(), check_document_decision();

            CREATE OR REPLACE FUNCTION check_transaction_documents() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                -- Counts one after the other. A posted transaction itself cannot be locked by the runtime role.
                PERFORM pg_advisory_xact_lock(hashtextextended('financial_documents:' || NEW.financial_transaction_id, 0));

                IF (SELECT count(*) FROM financial_transaction_documents
                    WHERE tenant_id = NEW.tenant_id AND financial_transaction_id = NEW.financial_transaction_id) >= 10 THEN
                    RAISE check_violation USING MESSAGE = 'A transaction has at most ten documents.';
                END IF;

                RETURN NEW;
            END $$;
            SQL);
        DB::beginTransaction();

        try {
            (require __DIR__.'/2027_01_07_000001_strengthen_document_history.php')->down();
        } finally {
            DB::rollBack();
        }
    }
};
