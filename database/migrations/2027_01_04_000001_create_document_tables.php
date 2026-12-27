<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Files that belong to financial transactions. The bytes are kept elsewhere, encrypted; see DocumentStore.
 * Only the scanner's role can say that a file is clean.
 */
return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        // Both first, so that nothing is created without them.
        $runtime = $this->runtimeRole();
        $scanner = $this->scannerRole();

        DB::unprepared(<<<'SQL'
            CREATE TABLE documents (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                -- Where the bytes are, and which key they were encrypted with.
                storage varchar(30) NOT NULL,
                encryption_key varchar(50) NOT NULL,
                -- Often names a person.
                original_name varchar(255) NOT NULL,
                mime_type varchar(50) NOT NULL,
                size_bytes integer NOT NULL,
                -- Of the bytes as they were uploaded.
                sha256 char(64) NOT NULL,
                is_sensitive boolean NOT NULL DEFAULT true,
                client_reference uuid NOT NULL,
                uploaded_by_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (tenant_id, id),
                UNIQUE (tenant_id, id, sha256),
                CONSTRAINT uq_document_client_reference UNIQUE (tenant_id, client_reference),
                FOREIGN KEY (tenant_id, uploaded_by_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT documents_storage_check CHECK (storage <> '' AND encryption_key <> ''),
                CONSTRAINT documents_name_check CHECK (original_name <> '' AND original_name !~ '[[:cntrl:]/\\]'),
                CONSTRAINT documents_type_check CHECK (mime_type IN ('application/pdf', 'image/jpeg', 'image/png')),
                CONSTRAINT documents_size_check CHECK (size_bytes BETWEEN 1 AND 10485760),
                CONSTRAINT documents_sha256_check CHECK (sha256 ~ '^[0-9a-f]{64}$')
            );
            -- To notice that the same file is used twice.
            CREATE INDEX documents_sha256_index ON documents (tenant_id, sha256);

            CREATE TABLE document_scans (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                document_id uuid NOT NULL,
                result varchar(20) NOT NULL,
                -- Of the bytes that were scanned: a result for other bytes than the uploaded ones cannot be saved.
                sha256 char(64),
                finding varchar(200),
                scanner varchar(100),
                -- When the scanner's signatures were made.
                signatures_at timestamptz,
                scanned_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT document_scans_same_bytes_foreign FOREIGN KEY (tenant_id, document_id, sha256)
                    REFERENCES documents (tenant_id, id, sha256) ON DELETE RESTRICT,
                CONSTRAINT document_scans_result_check CHECK (CASE result
                    -- Old signatures miss what is new, so they prove nothing.
                    WHEN 'clean' THEN num_nulls(sha256, scanner, signatures_at) = 0 AND signatures_at > scanned_at - interval '3 days'
                    WHEN 'infected' THEN num_nulls(sha256, scanner, finding) = 0
                    WHEN 'unscannable' THEN true
                    WHEN 'failed' THEN true
                    ELSE false END),
                CONSTRAINT document_scans_finding_check CHECK (finding IS NULL OR result = 'infected')
            );
            CREATE INDEX document_scans_document_index ON document_scans (tenant_id, document_id, scanned_at);

            CREATE TABLE financial_transaction_documents (
                -- A document belongs to one transaction, for good.
                document_id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                financial_transaction_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, financial_transaction_id) REFERENCES financial_transactions (tenant_id, id) ON DELETE RESTRICT
            );
            CREATE INDEX financial_transaction_documents_transaction_index ON financial_transaction_documents (tenant_id, financial_transaction_id);

            -- Who did what with a document, for good. Never names or contents, so only a code fits.
            CREATE TABLE document_events (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                document_id uuid NOT NULL,
                event varchar(50) NOT NULL CONSTRAINT document_events_code_check CHECK (event ~ '^[a-z_]+$'),
                actor_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (tenant_id, actor_user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT
            );
            CREATE INDEX document_events_document_index ON document_events (tenant_id, document_id, created_at);

            -- The one definition of what the scans say. Once infected, always infected. A failed scan says nothing about
            -- the file, so an earlier result stands. It uses the reader's own rights, so row-level security applies.
            CREATE VIEW document_states WITH (security_invoker = true) AS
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
            CREATE TRIGGER financial_transaction_documents_check BEFORE INSERT ON financial_transaction_documents
                FOR EACH ROW EXECUTE FUNCTION check_transaction_documents();
            CREATE TRIGGER financial_transaction_documents_isolation BEFORE INSERT ON financial_transaction_documents
                FOR EACH ROW EXECUTE FUNCTION require_read_committed();

            CREATE OR REPLACE FUNCTION check_document_belongs() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM financial_transaction_documents WHERE tenant_id = NEW.tenant_id AND document_id = NEW.id) THEN
                    RAISE check_violation USING MESSAGE = 'A document must belong to a transaction. Otherwise nobody could reach it.';
                END IF;

                RETURN NULL;
            END $$;
            -- At the commit, because the document comes first.
            CREATE CONSTRAINT TRIGGER documents_belong AFTER INSERT ON documents DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION check_document_belongs();
            SQL);

        // Nothing can be changed or deleted. What later parts need, they add.
        $this->secureTenantTable('documents', 'SELECT, INSERT (id, tenant_id, storage, encryption_key, original_name, mime_type, size_bytes, sha256, client_reference, uploaded_by_user_id)');
        $this->secureTenantTable('document_scans', 'SELECT');
        $this->secureTenantTable('financial_transaction_documents', 'SELECT, INSERT (document_id, tenant_id, financial_transaction_id)');
        $this->secureTenantTable('document_events', 'SELECT, INSERT (id, tenant_id, document_id, event, actor_user_id)');

        // The scanner sees neither names of files nor who uploaded them.
        DB::unprepared(<<<SQL
            GRANT SELECT ON document_states TO {$runtime};
            GRANT SELECT (id, tenant_id, storage, encryption_key, mime_type, size_bytes, sha256, created_at) ON documents TO {$scanner};
            GRANT SELECT, INSERT (id, tenant_id, document_id, result, sha256, finding, scanner, signatures_at) ON document_scans TO {$scanner};
            GRANT SELECT ON document_states TO {$scanner};
            SQL);
    }

    /**
     * Only while there are no documents: files without their records could neither be found nor decrypted.
     * Also refuses whatever the migration before it refuses, so that a rollback does not stop between them.
     */
    public function down(): void
    {
        $this->ensureTheOneBeforeCouldFollow();
        DB::unprepared(<<<'SQL'
            -- A constraint checks every row. A query would see none, because row-level security applies to the owner too.
            ALTER TABLE documents ADD CONSTRAINT documents_none_check CHECK (false);
            DROP VIEW document_states;
            DROP TABLE document_events, financial_transaction_documents, document_scans, documents;
            DROP FUNCTION check_transaction_documents(), check_document_belongs();
            SQL);
    }

    /** Tries it, and takes that back. Its reasons to refuse are written down only there. */
    private function ensureTheOneBeforeCouldFollow(): void
    {
        DB::beginTransaction();

        try {
            (require __DIR__.'/2027_01_03_000001_hand_out_vouchers_from_accounts.php')->down();
        } finally {
            DB::rollBack();
        }
    }

    /** The quoted role that saves results of scans. The application must not be able to act as it. */
    private function scannerRole(): string
    {
        $name = (string) config('database.connections.pgsql_scanner.username');
        $role = DB::selectOne('select rolsuper or rolbypassrls as unrestricted, pg_has_role(?::name, oid, \'member\') as reachable, rolname = current_user as owner
            from pg_roles where rolname = ?', [config('database.connections.pgsql.username'), $name]);

        if ($role === null) {
            throw new RuntimeException("The role \"{$name}\" of the scanner does not exist. Create it first, as docs/documents.md describes.");
        }

        if ($role->unrestricted || $role->reachable || $role->owner) {
            throw new RuntimeException("The role \"{$name}\" of the scanner must be restricted, and separate from those of the application and the owner.");
        }

        return '"'.str_replace('"', '""', $name).'"';
    }
};
