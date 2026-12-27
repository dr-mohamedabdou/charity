<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Closes ways around the rules for documents that direct SQL left open. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Also for marks that were saved before they were checked: none of the uploader, and none for assistance.
            CREATE OR REPLACE VIEW document_sensitivity WITH (security_invoker = true) AS
                SELECT d.tenant_id, d.id AS document_id, EXISTS (SELECT 1 FROM financial_transaction_documents l
                        JOIN financial_transactions t ON t.tenant_id = l.tenant_id AND t.id = l.financial_transaction_id
                        WHERE l.tenant_id = d.tenant_id AND l.document_id = d.id AND t.assistance_distribution_id IS NOT NULL)
                    OR COALESCE(
                        (SELECT e.event = 'marked_sensitive' FROM document_events e WHERE e.tenant_id = d.tenant_id AND e.document_id = d.id
                            AND (e.event = 'marked_sensitive' OR (e.event = 'marked_ordinary' AND e.actor_user_id <> d.uploaded_by_user_id))
                            ORDER BY e.created_at DESC LIMIT 1),
                        d.is_sensitive) AS is_sensitive
                FROM documents d;

            -- Not for what is there already, which cannot be changed. Whatever adds another event extends the list.
            ALTER TABLE document_events ADD CONSTRAINT document_events_known_check
                CHECK (event IN ('uploaded', 'downloaded', 'download_refused', 'marked_ordinary', 'marked_sensitive')) NOT VALID;
            -- The few that scanning looks for every minute.
            CREATE INDEX document_scans_useless_index ON document_scans (tenant_id, document_id) WHERE result IN ('infected', 'unscannable');

            CREATE OR REPLACE FUNCTION check_document_event() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                -- One after the other until the commit, each later than the last. Otherwise a transaction that began long ago
                -- could add something that seems to have happened before what everybody has seen already.
                PERFORM pg_advisory_xact_lock(hashtextextended('document_events:' || NEW.document_id, 0));
                NEW.created_at := GREATEST(clock_timestamp(), (SELECT max(created_at) + interval '1 microsecond' FROM document_events
                    WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id));

                IF NEW.event = 'uploaded' AND (EXISTS (SELECT 1 FROM document_events WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id)
                    OR EXISTS (SELECT 1 FROM documents WHERE tenant_id = NEW.tenant_id AND id = NEW.document_id AND uploaded_by_user_id <> NEW.actor_user_id)) THEN
                    RAISE check_violation USING MESSAGE = 'A history begins with its one upload, by whoever uploaded the document.';
                END IF;

                -- The application sends a file only after this was saved.
                IF NEW.event = 'downloaded' AND NOT EXISTS (SELECT 1 FROM document_states
                    WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id AND state = 'clean') THEN
                    RAISE check_violation USING MESSAGE = 'Only a clean document can be downloaded.';
                END IF;

                IF NEW.event IN ('marked_ordinary', 'marked_sensitive') THEN
                    -- What it belongs to decides whether it can be ordinary, and never changes once it is there.
                    IF NOT EXISTS (SELECT 1 FROM financial_transaction_documents WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id) THEN
                        RAISE check_violation USING MESSAGE = 'The document must belong to a transaction first.';
                    END IF;

                    IF EXISTS (SELECT 1 FROM document_sensitivity WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id
                        AND is_sensitive = (NEW.event = 'marked_sensitive')) THEN
                        RAISE check_violation USING MESSAGE = 'The document is marked like that already.';
                    END IF;
                END IF;

                IF NEW.event = 'marked_ordinary' THEN
                    IF EXISTS (SELECT 1 FROM documents WHERE tenant_id = NEW.tenant_id AND id = NEW.document_id AND uploaded_by_user_id = NEW.actor_user_id) THEN
                        RAISE check_violation USING MESSAGE = 'Someone other than the uploader decides that a document is ordinary.';
                    END IF;

                    IF EXISTS (SELECT 1 FROM financial_transaction_documents l
                        JOIN financial_transactions t ON t.tenant_id = l.tenant_id AND t.id = l.financial_transaction_id
                        WHERE l.tenant_id = NEW.tenant_id AND l.document_id = NEW.document_id AND t.assistance_distribution_id IS NOT NULL) THEN
                        RAISE check_violation USING MESSAGE = 'Documents of assistance are always sensitive.';
                    END IF;
                END IF;

                RETURN NEW;
            END $$;

            -- At a stricter level, a mark or finding that someone else just saved would be missed.
            DROP TRIGGER document_events_isolation ON document_events;
            CREATE TRIGGER document_events_isolation BEFORE INSERT ON document_events FOR EACH ROW EXECUTE FUNCTION require_read_committed();
            SQL);
    }

    /** Back to the migration before it. Refuses whatever that one refuses, so that a rollback does not stop between them. */
    public function down(): void
    {
        $previous = require __DIR__.'/2027_01_06_000001_open_documents.php';
        DB::unprepared(<<<'SQL'
            DROP TRIGGER document_events_isolation ON document_events;
            DROP TRIGGER document_events_check ON document_events;
            DROP FUNCTION check_document_event();
            DROP VIEW document_sensitivity;
            DROP INDEX document_scans_useless_index;
            ALTER TABLE document_events DROP CONSTRAINT document_events_known_check;
            SQL);
        $previous->up();
        DB::beginTransaction();

        try {
            $previous->down();
        } finally {
            DB::rollBack();
        }
    }
};
