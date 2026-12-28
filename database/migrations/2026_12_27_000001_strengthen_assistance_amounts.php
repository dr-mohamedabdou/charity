<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Finance will rely on these amounts, so PostgreSQL checks them whoever writes them. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE tenants ADD CONSTRAINT tenants_id_currency_unique UNIQUE (id, currency_code);

            -- Money is in the organization's currency. The key also makes a change of currency wait for
            -- requests that are being saved, which the trigger on tenants cannot see.
            ALTER TABLE assistance_request_items
                ADD COLUMN currency char(3) GENERATED ALWAYS AS (CASE WHEN kind = 'money' THEN unit::char(3) END) STORED,
                ADD CONSTRAINT assistance_request_items_currency_foreign FOREIGN KEY (tenant_id, currency)
                    REFERENCES tenants (id, currency_code) ON DELETE RESTRICT,
                -- NaN counts as greater than any number, so it would pass every other check.
                ADD CONSTRAINT assistance_request_items_number_check CHECK (quantity <> 'NaN' AND estimated_unit_value <> 'NaN');
            ALTER TABLE approval_action_items
                ADD CONSTRAINT approval_action_items_number_check CHECK (previous_quantity <> 'NaN' AND quantity <> 'NaN');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE approval_action_items DROP CONSTRAINT approval_action_items_number_check;
            ALTER TABLE assistance_request_items DROP CONSTRAINT assistance_request_items_number_check, DROP COLUMN currency;
            ALTER TABLE tenants DROP CONSTRAINT tenants_id_currency_unique;
            SQL);
    }
};
