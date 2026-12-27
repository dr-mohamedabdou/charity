<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Whoever asked for a deletion must still be allowed to when it is confirmed. A hold neither deadlocks with other steps nor lets the 30 days run out. */
return new class extends Migration
{
    public function up(): void
    {
        $this->replaceChecks(' AND NOT present.is_on_hold', <<<'SQL'


                -- Two people with the right to do it, not one and someone who had it once.
                IF NEW.step = 'deletion_confirmed' AND NOT may_reach_transaction(NEW.tenant_id, present.requested_by_user_id, transaction_id,
                    VARIADIC ARRAY['financial_transactions.view', 'financial_documents.view', 'financial_documents.delete']
                        || CASE WHEN (SELECT is_sensitive FROM document_sensitivity WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id) IS NOT FALSE
                            THEN ARRAY['financial_documents.view_sensitive'] ELSE ARRAY[]::text[] END) THEN
                    RAISE check_violation USING MESSAGE = 'Whoever asked for the deletion may no longer do so.';
                END IF;
            SQL, <<<'SQL'

                -- In the same order as the other steps. The foreign key would lock it later.
                PERFORM 1 FROM financial_transactions WHERE tenant_id = NEW.tenant_id AND id = NEW.financial_transaction_id FOR UPDATE;
            SQL);
    }

    /** Refuses whatever the migration before it refuses, so that a rollback does not stop between them. */
    public function down(): void
    {
        $this->replaceChecks('', '', '');
        DB::beginTransaction();

        try {
            (require __DIR__.'/2027_01_10_000001_keep_and_delete_documents.php')->down();
        } finally {
            DB::rollBack();
        }
    }

    private function replaceChecks(string $unlessHeld, string $requesterToo, string $rowFirst): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION check_document_keeping() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS \$\$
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
                        WHERE tenant_id = NEW.tenant_id AND document_id = NEW.document_id AND step = 'removed') < clock_timestamp() - interval '30 days'{$unlessHeld} THEN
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
                END IF;{$requesterToo}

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
            END \$\$;

            CREATE OR REPLACE FUNCTION check_document_hold() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS \$\$
            BEGIN{$rowFirst}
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
            END \$\$;
            SQL);
    }
};
