<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * How long documents are kept, holds, removing wrong files from drafts, and permanent deletion by two people.
 * The records stay; only the bytes and the name of the file go.
 */
return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE document_keeping_steps (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                document_id uuid NOT NULL,
                step varchar(20) NOT NULL,
                -- Why it may go. People see it when they confirm.
                ground varchar(20),
                reason text,
                -- The request that is confirmed or declined.
                request_id uuid,
                actor_user_id uuid NOT NULL,
                -- Given by the trigger, later than the one before.
                created_at timestamptz NOT NULL,
                UNIQUE (tenant_id, document_id, id),
                CONSTRAINT uq_document_keeping_step UNIQUE (tenant_id, document_id, created_at),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, actor_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, document_id, request_id) REFERENCES document_keeping_steps (tenant_id, document_id, id) ON DELETE RESTRICT,
                CONSTRAINT document_keeping_steps_step_check CHECK (CASE
                    WHEN step IN ('removed', 'restored') THEN num_nonnulls(ground, reason, request_id) = 0
                    WHEN step = 'deletion_requested' THEN COALESCE(ground IN ('must_not_be_here', 'period_over'), false) AND request_id IS NULL AND COALESCE(btrim(reason), '') <> ''
                    WHEN step = 'deletion_declined' THEN ground IS NULL AND request_id IS NOT NULL AND COALESCE(btrim(reason), '') <> ''
                    WHEN step = 'deletion_confirmed' THEN num_nonnulls(ground, reason) = 0 AND request_id IS NOT NULL
                    ELSE false END)
            );
            -- The few that the clean-up looks for every minute.
            CREATE INDEX document_keeping_steps_going_index ON document_keeping_steps (tenant_id, document_id) WHERE step IN ('removed', 'deletion_confirmed');

            -- For a dispute or an audit. It covers all documents of the transaction, also later ones.
            CREATE TABLE financial_document_holds (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                financial_transaction_id uuid NOT NULL,
                step varchar(20) NOT NULL CONSTRAINT financial_document_holds_step_check CHECK (step IN ('placed', 'released')),
                reason text NOT NULL CONSTRAINT financial_document_holds_reason_check CHECK (btrim(reason) <> ''),
                actor_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT uq_financial_document_hold UNIQUE (tenant_id, financial_transaction_id, created_at),
                FOREIGN KEY (tenant_id, financial_transaction_id) REFERENCES financial_transactions (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, actor_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT
            );

            -- How many full financial years after that of the transaction. The latest counts.
            CREATE TABLE financial_document_periods (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                number integer NOT NULL,
                years integer NOT NULL CONSTRAINT financial_document_periods_years_check CHECK (years BETWEEN 5 AND 100),
                created_by_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT uq_financial_document_period UNIQUE (tenant_id, number),
                FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT
            );

            -- The bytes are gone. Only the scanner's role, which deletes them, can say so.
            CREATE TABLE document_erasures (
                document_id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                -- "listed": deleted before the database went back to a backup that does not know it.
                kind varchar(20) NOT NULL CONSTRAINT document_erasures_kind_check CHECK (kind IN ('removal', 'deletion', 'listed')),
                created_at timestamptz NOT NULL,
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id) ON DELETE RESTRICT
            );
            CREATE INDEX document_erasures_tenant_index ON document_erasures (tenant_id);

            -- Whoever takes only the clean ones from here needs to know nothing about deletion.
            CREATE OR REPLACE VIEW document_states WITH (security_invoker = true) AS
                SELECT d.tenant_id, d.id AS document_id, CASE
                    WHEN EXISTS (SELECT 1 FROM document_erasures e WHERE e.tenant_id = d.tenant_id AND e.document_id = d.id)
                        OR EXISTS (SELECT 1 FROM document_keeping_steps k WHERE k.tenant_id = d.tenant_id AND k.document_id = d.id AND k.step = 'deletion_confirmed') THEN 'deleted'
                    WHEN (SELECT k.step FROM document_keeping_steps k WHERE k.tenant_id = d.tenant_id AND k.document_id = d.id AND k.step IN ('removed', 'restored')
                        ORDER BY k.created_at DESC LIMIT 1) = 'removed' THEN 'removed'
                    WHEN EXISTS (SELECT 1 FROM document_scans s WHERE s.tenant_id = d.tenant_id AND s.document_id = d.id AND s.result = 'infected') THEN 'infected'
                    ELSE COALESCE(
                        -- Of two at the same moment, the one that is not clean.
                        (SELECT s.result FROM document_scans s WHERE s.tenant_id = d.tenant_id AND s.document_id = d.id AND s.result IN ('clean', 'unscannable')
                            ORDER BY s.scanned_at DESC, s.result DESC LIMIT 1),
                        (SELECT s.result FROM document_scans s WHERE s.tenant_id = d.tenant_id AND s.document_id = d.id AND s.result = 'failed' LIMIT 1),
                        'waiting')
                    END AS state
                FROM documents d;

            CREATE VIEW financial_document_hold_states WITH (security_invoker = true) AS
                SELECT h.tenant_id, h.financial_transaction_id FROM financial_document_holds h
                WHERE h.step = 'placed' AND NOT EXISTS (SELECT 1 FROM financial_document_holds n
                    WHERE n.tenant_id = h.tenant_id AND n.financial_transaction_id = h.financial_transaction_id AND n.created_at > h.created_at);

            -- Whose bytes are to be deleted now. A hold stops that until the last moment.
            CREATE VIEW document_erasures_due WITH (security_invoker = true) AS
                SELECT k.tenant_id, k.document_id, CASE k.step WHEN 'removed' THEN 'removal' ELSE 'deletion' END AS kind
                FROM document_keeping_steps k JOIN financial_transaction_documents l ON l.tenant_id = k.tenant_id AND l.document_id = k.document_id
                WHERE (k.step = 'deletion_confirmed' OR (k.step = 'removed' AND k.created_at < now() - interval '30 days'
                        AND NOT EXISTS (SELECT 1 FROM document_keeping_steps n WHERE n.tenant_id = k.tenant_id AND n.document_id = k.document_id
                            AND n.step IN ('restored', 'deletion_confirmed') AND n.created_at > k.created_at)))
                    AND NOT EXISTS (SELECT 1 FROM financial_document_hold_states h WHERE h.tenant_id = l.tenant_id AND h.financial_transaction_id = l.financial_transaction_id);

            -- Until when each document is kept, whether something holds it, and the request that waits for a second person.
            CREATE VIEW document_keeping WITH (security_invoker = true) AS
                SELECT l.tenant_id, l.document_id, l.financial_transaction_id,
                    EXISTS (SELECT 1 FROM financial_document_hold_states h WHERE h.tenant_id = l.tenant_id AND h.financial_transaction_id = l.financial_transaction_id) AS is_on_hold,
                    CASE t.status
                        WHEN 'cancelled' THEN ((t.cancelled_at AT TIME ZONE 'UTC')::date + interval '1 year')::date
                        -- Whatever month a financial year begins in, that of the transaction ends within a year after it. An original stays as long as its reversal, which is never older.
                        WHEN 'posted' THEN (GREATEST(t.transaction_date, (SELECT max(r.transaction_date) FROM financial_transactions r
                            WHERE r.tenant_id = t.tenant_id AND r.reverses_transaction_id = t.id AND r.status = 'posted')) + make_interval(years => p.years + 1))::date
                    END AS kept_until,
                    q.id AS request_id, q.ground, q.reason, q.actor_user_id AS requested_by_user_id, q.created_at AS requested_at
                FROM financial_transaction_documents l
                JOIN financial_transactions t ON t.tenant_id = l.tenant_id AND t.id = l.financial_transaction_id
                LEFT JOIN LATERAL (SELECT x.years FROM financial_document_periods x WHERE x.tenant_id = l.tenant_id ORDER BY x.number DESC LIMIT 1) p ON true
                LEFT JOIN document_keeping_steps q ON q.tenant_id = l.tenant_id AND q.document_id = l.document_id AND q.step = 'deletion_requested'
                    AND NOT EXISTS (SELECT 1 FROM document_keeping_steps a WHERE a.tenant_id = q.tenant_id AND a.document_id = q.document_id AND a.request_id = q.id);

            -- Whether one account of the transaction is open to this person with all these permissions.
            CREATE OR REPLACE FUNCTION may_reach_transaction(tenant uuid, person uuid, subject uuid, VARIADIC permissions text[]) RETURNS boolean
                LANGUAGE sql SET search_path = public, pg_temp AS $$
                SELECT EXISTS (SELECT 1 FROM financial_transactions t JOIN financial_accounts a ON a.tenant_id = t.tenant_id AND a.id IN (t.source_account_id, t.destination_account_id)
                    WHERE t.tenant_id = tenant AND t.id = subject
                        AND NOT EXISTS (SELECT 1 FROM unnest(permissions) needed WHERE user_may(tenant, person, needed, a.branch_id) IS NOT TRUE)
                        AND (user_may(tenant, person, 'financial_accounts.oversee', a.branch_id)
                            OR EXISTS (SELECT 1 FROM financial_account_assignments s WHERE s.tenant_id = tenant AND s.financial_account_id = a.id
                                AND s.user_id = person AND s.ended_at IS NULL)))
            $$;

            CREATE OR REPLACE FUNCTION check_document_keeping() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE
                transaction_id uuid := (SELECT financial_transaction_id FROM financial_transaction_documents WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id);
                present document_keeping%ROWTYPE;
                present_state varchar;
                present_status varchar;
                needed text[] := ARRAY['financial_transactions.view'];
            BEGIN
                -- A draft is not posted meanwhile with evidence that is just going.
                PERFORM 1 FROM financial_transactions WHERE tenant_id = NEW.tenant_id AND id = transaction_id FOR UPDATE;
                PERFORM pg_advisory_xact_lock(hashtextextended('document_keeping:' || transaction_id, 0));
                -- What follows sees what others did before.
                SELECT * INTO present FROM document_keeping WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id;
                SELECT state INTO present_state FROM document_states WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id;
                SELECT status INTO present_status FROM financial_transactions WHERE tenant_id = NEW.tenant_id AND id = transaction_id;
                NEW.created_at := GREATEST(clock_timestamp(), (SELECT max(created_at) + interval '1 microsecond' FROM document_keeping_steps
                    WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id));

                IF present.document_id IS NULL OR present_state IS NULL OR present_state = 'deleted' THEN
                    RAISE check_violation USING MESSAGE = 'The document must belong to a transaction, and not be deleted.';
                ELSIF present.is_on_hold AND NEW.step IN ('removed', 'deletion_requested', 'deletion_confirmed') THEN
                    RAISE check_violation USING MESSAGE = 'The documents of this transaction are on hold.';
                END IF;

                IF NEW.step = 'removed' THEN
                    IF present_state = 'removed' OR present_status <> 'draft'
                        OR NOT EXISTS (SELECT 1 FROM documents WHERE tenant_id = NEW.tenant_id AND id = NEW.document_id AND uploaded_by_user_id = NEW.actor_user_id) THEN
                        RAISE check_violation USING MESSAGE = 'Only the uploader removes a document, and only from a draft.';
                    END IF;
                ELSIF NEW.step = 'restored' THEN
                    -- The same lock as for a new document, because it counts again.
                    PERFORM pg_advisory_xact_lock(hashtextextended('financial_documents:' || transaction_id, 0));

                    IF present_state <> 'removed' OR present_status = 'cancelled' OR (SELECT max(created_at) FROM document_keeping_steps
                        WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id AND step = 'removed') < clock_timestamp() - interval '30 days' THEN
                        RAISE check_violation USING MESSAGE = 'Only a removed document can be brought back, and only within 30 days.';
                    ELSIF (SELECT count(*) FROM financial_transaction_documents l JOIN document_states s ON s.tenant_id = l.tenant_id AND s.document_id = l.document_id
                        WHERE l.tenant_id = NEW.tenant_id AND l.financial_transaction_id = transaction_id AND s.state NOT IN ('infected', 'unscannable', 'removed', 'deleted')) >= 10 THEN
                        RAISE check_violation USING MESSAGE = 'A transaction has at most ten documents.';
                    END IF;
                ELSIF NEW.step = 'deletion_requested' THEN
                    IF present.request_id IS NOT NULL THEN
                        RAISE check_violation USING MESSAGE = 'Its deletion is requested already.';
                    END IF;
                ELSIF present.request_id IS DISTINCT FROM NEW.request_id THEN
                    RAISE check_violation USING MESSAGE = 'This request is no longer open.';
                ELSIF NEW.step = 'deletion_confirmed' AND present.requested_by_user_id = NEW.actor_user_id THEN
                    RAISE check_violation USING MESSAGE = 'Someone else confirms the deletion.';
                END IF;

                IF (CASE NEW.step WHEN 'deletion_requested' THEN NEW.ground WHEN 'deletion_confirmed' THEN present.ground END) = 'period_over'
                    AND (present.kept_until < current_date) IS NOT TRUE THEN
                    RAISE check_violation USING MESSAGE = 'The document must be kept longer.';
                END IF;

                IF NEW.step IN ('removed', 'restored') THEN
                    needed := needed || 'financial_documents.upload'::text;
                ELSE
                    needed := needed || ARRAY['financial_documents.view', 'financial_documents.delete'];

                    IF (SELECT is_sensitive FROM document_sensitivity WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id) IS NOT FALSE THEN
                        needed := needed || 'financial_documents.view_sensitive'::text;
                    END IF;
                END IF;

                IF NOT may_reach_transaction(NEW.tenant_id, NEW.actor_user_id, transaction_id, VARIADIC needed) THEN
                    RAISE check_violation USING MESSAGE = 'This person may not do this with the document.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER document_keeping_steps_check BEFORE INSERT ON document_keeping_steps FOR EACH ROW EXECUTE FUNCTION check_document_keeping();
            CREATE TRIGGER document_keeping_steps_isolation BEFORE INSERT ON document_keeping_steps FOR EACH ROW EXECUTE FUNCTION require_read_committed();

            CREATE OR REPLACE FUNCTION check_document_hold() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                PERFORM pg_advisory_xact_lock(hashtextextended('document_keeping:' || NEW.financial_transaction_id, 0));
                NEW.created_at := GREATEST(clock_timestamp(), (SELECT max(created_at) + interval '1 microsecond' FROM financial_document_holds
                    WHERE tenant_id = NEW.tenant_id AND financial_transaction_id = NEW.financial_transaction_id));

                IF (NEW.step = 'released') <> EXISTS (SELECT 1 FROM financial_document_hold_states
                    WHERE tenant_id = NEW.tenant_id AND financial_transaction_id = NEW.financial_transaction_id) THEN
                    RAISE check_violation USING MESSAGE = 'It is on hold already, or was not.';
                -- Without a branch: for people with access to the whole organization.
                ELSIF NOT (user_may(NEW.tenant_id, NEW.actor_user_id, 'financial_documents.manage_rules', NULL)
                    AND may_reach_transaction(NEW.tenant_id, NEW.actor_user_id, NEW.financial_transaction_id, 'financial_transactions.view', 'financial_documents.view')) THEN
                    RAISE check_violation USING MESSAGE = 'This person may not put documents on hold.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_document_holds_check BEFORE INSERT ON financial_document_holds FOR EACH ROW EXECUTE FUNCTION check_document_hold();
            CREATE TRIGGER financial_document_holds_isolation BEFORE INSERT ON financial_document_holds FOR EACH ROW EXECUTE FUNCTION require_read_committed();

            CREATE OR REPLACE FUNCTION number_document_period() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                PERFORM pg_advisory_xact_lock(hashtextextended('financial_document_periods:' || NEW.tenant_id, 0));
                NEW.number := COALESCE((SELECT max(number) FROM financial_document_periods WHERE tenant_id = NEW.tenant_id), 0) + 1;
                NEW.created_at := clock_timestamp();

                IF NOT user_may(NEW.tenant_id, NEW.created_by_user_id, 'financial_documents.manage_rules', NULL) THEN
                    RAISE check_violation USING MESSAGE = 'This person may not decide how long documents are kept.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER financial_document_periods_number BEFORE INSERT ON financial_document_periods FOR EACH ROW EXECUTE FUNCTION number_document_period();
            CREATE TRIGGER financial_document_periods_isolation BEFORE INSERT ON financial_document_periods FOR EACH ROW EXECUTE FUNCTION require_read_committed();

            CREATE OR REPLACE FUNCTION check_document_erasure() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                PERFORM pg_advisory_xact_lock(hashtextextended('document_keeping:' || (SELECT financial_transaction_id FROM financial_transaction_documents
                    WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id), 0));
                NEW.created_at := clock_timestamp();

                -- Someone may just have brought it back or put it on hold.
                IF NEW.kind <> 'listed' AND NOT EXISTS (SELECT 1 FROM document_erasures_due
                    WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id AND kind = NEW.kind) THEN
                    RAISE check_violation USING MESSAGE = 'Nobody decided that this document goes.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER document_erasures_check BEFORE INSERT ON document_erasures FOR EACH ROW EXECUTE FUNCTION check_document_erasure();
            CREATE TRIGGER document_erasures_isolation BEFORE INSERT ON document_erasures FOR EACH ROW EXECUTE FUNCTION require_read_committed();

            -- The name often names a person. As the owner, because nobody else can change a record; row-level security applies all the same.
            CREATE OR REPLACE FUNCTION erase_document_name() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            BEGIN
                UPDATE public.documents SET original_name = 'deleted' WHERE tenant_id = NEW.tenant_id AND id = NEW.document_id;

                RETURN NULL;
            END $$;
            REVOKE ALL ON FUNCTION erase_document_name() FROM PUBLIC;
            CREATE TRIGGER document_erasures_name AFTER INSERT ON document_erasures FOR EACH ROW EXECUTE FUNCTION erase_document_name();
            SQL);
        $this->limitDocuments("'infected', 'unscannable', 'removed', 'deleted'");

        $this->secureTenantTable('document_keeping_steps', 'SELECT, INSERT (id, tenant_id, document_id, step, ground, reason, request_id, actor_user_id)');
        $this->secureTenantTable('financial_document_holds', 'SELECT, INSERT (id, tenant_id, financial_transaction_id, step, reason, actor_user_id)');
        $this->secureTenantTable('financial_document_periods', 'SELECT, INSERT (id, tenant_id, years, created_by_user_id)');
        $this->secureTenantTable('document_erasures', 'SELECT');
        $scanner = '"'.str_replace('"', '""', (string) config('database.connections.pgsql_scanner.username')).'"';
        // Neither people nor reasons.
        DB::unprepared(<<<SQL
            GRANT SELECT ON financial_document_hold_states, document_keeping TO {$this->runtimeRole()};
            GRANT SELECT (tenant_id, document_id, step, created_at) ON document_keeping_steps TO {$scanner};
            GRANT SELECT (tenant_id, financial_transaction_id, step, created_at) ON financial_document_holds TO {$scanner};
            GRANT SELECT (tenant_id, document_id, financial_transaction_id) ON financial_transaction_documents TO {$scanner};
            GRANT SELECT, INSERT (tenant_id, document_id, kind) ON document_erasures TO {$scanner};
            GRANT SELECT ON financial_document_hold_states, document_erasures_due TO {$scanner};
            SQL);
    }

    /** Only while nothing was decided. Refuses whatever the migration before it refuses, so that a rollback does not stop between them. */
    public function down(): void
    {
        $scanner = '"'.str_replace('"', '""', (string) config('database.connections.pgsql_scanner.username')).'"';
        DB::unprepared(<<<SQL
            -- A constraint checks every row. A query would see none, because row-level security applies to the owner too.
            ALTER TABLE document_keeping_steps ADD CONSTRAINT document_keeping_steps_none_check CHECK (false);
            ALTER TABLE financial_document_holds ADD CONSTRAINT financial_document_holds_none_check CHECK (false);
            ALTER TABLE financial_document_periods ADD CONSTRAINT financial_document_periods_none_check CHECK (false);
            ALTER TABLE document_erasures ADD CONSTRAINT document_erasures_none_check CHECK (false);

            CREATE OR REPLACE VIEW document_states WITH (security_invoker = true) AS
                SELECT d.tenant_id, d.id AS document_id, CASE
                    WHEN EXISTS (SELECT 1 FROM document_scans s WHERE s.tenant_id = d.tenant_id AND s.document_id = d.id AND s.result = 'infected') THEN 'infected'
                    ELSE COALESCE(
                        -- Of two at the same moment, the one that is not clean.
                        (SELECT s.result FROM document_scans s WHERE s.tenant_id = d.tenant_id AND s.document_id = d.id AND s.result IN ('clean', 'unscannable')
                            ORDER BY s.scanned_at DESC, s.result DESC LIMIT 1),
                        (SELECT s.result FROM document_scans s WHERE s.tenant_id = d.tenant_id AND s.document_id = d.id AND s.result = 'failed' LIMIT 1),
                        'waiting')
                    END AS state
                FROM documents d;
            REVOKE SELECT (tenant_id, document_id, financial_transaction_id) ON financial_transaction_documents FROM {$scanner};
            DROP VIEW document_keeping, document_erasures_due, financial_document_hold_states;
            DROP TABLE document_erasures, financial_document_periods, financial_document_holds, document_keeping_steps;
            DROP FUNCTION erase_document_name(), check_document_erasure(), number_document_period(), check_document_hold(), check_document_keeping(), may_reach_transaction(uuid, uuid, uuid, text[]);
            SQL);
        $this->limitDocuments("'infected', 'unscannable'");
        DB::beginTransaction();

        try {
            (require __DIR__.'/2027_01_09_000001_begin_document_histories_with_the_upload.php')->down();
        } finally {
            DB::rollBack();
        }
    }

    /** What nobody can use does not take the place of evidence, but cannot be piled up either. */
    private function limitDocuments(string $useless): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION check_transaction_documents() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS \$\$
            BEGIN
                -- Counts one after the other. A posted transaction itself cannot be locked by the runtime role.
                PERFORM pg_advisory_xact_lock(hashtextextended('financial_documents:' || NEW.financial_transaction_id, 0));

                IF (SELECT count(*) >= 30 OR count(*) FILTER (WHERE s.state NOT IN ({$useless})) >= 10
                    FROM financial_transaction_documents l JOIN document_states s ON s.tenant_id = l.tenant_id AND s.document_id = l.document_id
                    WHERE l.tenant_id = NEW.tenant_id AND l.financial_transaction_id = NEW.financial_transaction_id) THEN
                    RAISE check_violation USING MESSAGE = 'A transaction has at most ten documents, and 30 with those that cannot be used.';
                END IF;

                RETURN NEW;
            END \$\$;
            SQL);
    }
};
