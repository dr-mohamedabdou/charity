<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Downloads, and which documents are sensitive. Both are entries in document_events, which nobody can change. */
return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        $runtime = $this->runtimeRole();

        DB::unprepared(<<<SQL
            -- The one definition of what is sensitive: the last mark counts, and without one the document itself, which is always sensitive.
            CREATE VIEW document_sensitivity WITH (security_invoker = true) AS
                SELECT d.tenant_id, d.id AS document_id, COALESCE(
                    (SELECT e.event = 'marked_sensitive' FROM document_events e WHERE e.tenant_id = d.tenant_id AND e.document_id = d.id
                        AND e.event IN ('marked_ordinary', 'marked_sensitive') ORDER BY e.created_at DESC LIMIT 1),
                    d.is_sensitive) AS is_sensitive
                FROM documents d;
            GRANT SELECT ON document_sensitivity TO {$runtime};

            CREATE OR REPLACE FUNCTION check_document_event() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS \$\$
            BEGIN
                -- The application sends a file only after this was saved.
                IF NEW.event = 'downloaded' AND NOT EXISTS (SELECT 1 FROM document_states
                    WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id AND state = 'clean') THEN
                    RAISE check_violation USING MESSAGE = 'Only a clean document can be downloaded.';
                END IF;

                IF NEW.event IN ('marked_ordinary', 'marked_sensitive') THEN
                    -- One after the other, each later than the last, so that it is certain which one counts.
                    PERFORM pg_advisory_xact_lock(hashtextextended('document_sensitivity:' || NEW.document_id, 0));
                    NEW.created_at := GREATEST(clock_timestamp(), (SELECT max(created_at) + interval '1 microsecond' FROM document_events
                        WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id AND event IN ('marked_ordinary', 'marked_sensitive')));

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
            END \$\$;
            CREATE TRIGGER document_events_check BEFORE INSERT ON document_events FOR EACH ROW EXECUTE FUNCTION check_document_event();
            -- At a stricter level, a mark that someone else just saved would be missed.
            CREATE TRIGGER document_events_isolation BEFORE INSERT ON document_events
                FOR EACH ROW WHEN (NEW.event IN ('marked_ordinary', 'marked_sensitive')) EXECUTE FUNCTION require_read_committed();
            SQL);
    }

    /** Refuses whatever the migration before it refuses, so that a rollback does not stop between them. */
    public function down(): void
    {
        // Before trying the other, whose tables this view reads. All of it is one transaction, so a refusal brings them back.
        DB::unprepared(<<<'SQL'
            DROP TRIGGER document_events_isolation ON document_events;
            DROP TRIGGER document_events_check ON document_events;
            DROP FUNCTION check_document_event();
            DROP VIEW document_sensitivity;
            SQL);
        DB::beginTransaction();

        try {
            (require __DIR__.'/2027_01_05_000001_let_the_scanner_find_tenants.php')->down();
        } finally {
            DB::rollBack();
        }
    }
};
