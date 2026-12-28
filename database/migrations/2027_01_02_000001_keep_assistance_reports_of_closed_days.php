<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** So that nothing recorded or changed later alters what a report of closed days says about assistance. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE assistance_distributions
                -- The day a delivery of money was reversed. Fixed, because the organization's timezone may change.
                ADD COLUMN reversed_on date,
                -- The number of the last closing before the delivery was saved, or 0. Deliveries made before the start can
                -- still be dated in closed books. Their time could not tell, because it is that of the beginning of the
                -- transaction, which may then have waited for a closing.
                ADD COLUMN closings_before integer;
            SQL);

        // Nothing else about existing deliveries changes, so nothing has to be checked or counted again.
        DB::unprepared('ALTER TABLE assistance_distributions DISABLE TRIGGER USER');
        $this->forEachTenant(fn () => DB::unprepared(<<<'SQL'
            UPDATE assistance_distributions d SET
                reversed_on = (d.reversed_at AT TIME ZONE (SELECT timezone FROM tenants WHERE id = d.tenant_id))::date,
                closings_before = (SELECT COALESCE(max(c.number), 0) FROM financial_closings c WHERE c.tenant_id = d.tenant_id AND COALESCE(c.locked_at, c.created_at) < d.created_at)
                WHERE d.kind = 'money';
            SQL));

        DB::unprepared(<<<'SQL'
            ALTER TABLE assistance_distributions ENABLE TRIGGER USER;
            ALTER TABLE assistance_distributions ADD CONSTRAINT assistance_distributions_closed_reports_check CHECK (
                (kind = 'money') = (closings_before IS NOT NULL) AND (kind = 'money' AND reversed_at IS NOT NULL) = (reversed_on IS NOT NULL));
            CREATE INDEX assistance_distributions_reversed_index ON assistance_distributions (tenant_id, reversed_on) WHERE reversed_on IS NOT NULL;

            -- Runs after check_money_delivery, which waits for a closing that has begun and makes later ones wait.
            CREATE OR REPLACE FUNCTION keep_closed_reports_of_assistance() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
            DECLARE latest financial_closings%ROWTYPE;
            BEGIN
                SELECT * INTO latest FROM financial_closings WHERE tenant_id = NEW.tenant_id ORDER BY number DESC LIMIT 1;

                IF TG_OP = 'INSERT' THEN
                    NEW.closings_before := COALESCE(latest.number, 0);
                ELSE
                    NEW.reversed_on := (NEW.reversed_at AT TIME ZONE (SELECT timezone FROM tenants WHERE id = NEW.tenant_id))::date;

                    IF NEW.reversed_on <= latest.closed_through THEN
                        RAISE check_violation USING MESSAGE = 'The books are closed for the day of this reversal.';
                    END IF;
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER assistance_distributions_reports BEFORE INSERT ON assistance_distributions
                FOR EACH ROW WHEN (NEW.kind = 'money') EXECUTE FUNCTION keep_closed_reports_of_assistance();
            CREATE TRIGGER assistance_distributions_reports_back BEFORE UPDATE ON assistance_distributions
                FOR EACH ROW WHEN (NEW.kind = 'money' AND OLD.reversed_at IS NULL AND NEW.reversed_at IS NOT NULL) EXECUTE FUNCTION keep_closed_reports_of_assistance();
            SQL);
    }

    /** Only while nothing is lost: refuses what the migration before it refuses, and days that can no longer be worked out. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            -- A constraint checks every row. A query would see none, because row-level security applies to the owner too.
            ALTER TABLE financial_closings ADD CONSTRAINT financial_closings_none_check CHECK (last_transaction_number IS NULL);
            ALTER TABLE financial_closings DROP CONSTRAINT financial_closings_none_check;
            SQL);
        $this->forEachTenant(fn () => DB::unprepared(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (SELECT 1 FROM assistance_distributions d JOIN tenants t ON t.id = d.tenant_id
                    WHERE d.reversed_on <> (d.reversed_at AT TIME ZONE t.timezone)::date) THEN
                    RAISE check_violation USING MESSAGE = 'The timezone was changed, so the days of reversals would be lost.';
                END IF;
            END $$;
            SQL));
        DB::unprepared(<<<'SQL'
            DROP TRIGGER assistance_distributions_reports_back ON assistance_distributions;
            DROP TRIGGER assistance_distributions_reports ON assistance_distributions;
            DROP FUNCTION keep_closed_reports_of_assistance();
            ALTER TABLE assistance_distributions
                DROP CONSTRAINT assistance_distributions_closed_reports_check,
                DROP COLUMN closings_before,
                DROP COLUMN reversed_on;
            SQL);
    }

    /** Row-level security also binds the owner, so tenants are handled one at a time. */
    private function forEachTenant(callable $callback): void
    {
        $present = DB::scalar("select current_setting('app.current_tenant_id', true)");

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::select("select set_config('app.current_tenant_id', ?, true)", [$tenantId]);
            $callback();
        }

        DB::select("select set_config('app.current_tenant_id', ?, true)", [$present ?? '']);
    }
};
