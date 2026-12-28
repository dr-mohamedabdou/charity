<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Otherwise direct SQL could save something else first, and then the upload would be refused for good. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION require_upload_first() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM document_events WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id AND event = 'uploaded') THEN
                    RAISE check_violation USING MESSAGE = 'A history begins with the upload.';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER document_events_upload_first BEFORE INSERT ON document_events
                FOR EACH ROW WHEN (NEW.event <> 'uploaded') EXECUTE FUNCTION require_upload_first();
            SQL);
    }

    /** Refuses whatever the migration before it refuses, so that a rollback does not stop between them. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER document_events_upload_first ON document_events;
            DROP FUNCTION require_upload_first();
            SQL);
        DB::beginTransaction();

        try {
            (require __DIR__.'/2027_01_08_000001_accept_documents_as_evidence.php')->down();
        } finally {
            DB::rollBack();
        }
    }
};
