<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** now() is when the transaction began, so whoever kept one open stayed signed in after the end. */
return new class extends Migration
{
    public function up(): void
    {
        $this->replaceFunction('clock_timestamp()');
    }

    public function down(): void
    {
        $this->replaceFunction('now()');
    }

    private function replaceFunction(string $time): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION current_actor() RETURNS uuid LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
                SELECT s.user_id FROM user_sign_ins s
                JOIN users u ON u.tenant_id = s.tenant_id AND u.id = s.user_id AND u.is_active
                JOIN tenants t ON t.id = s.tenant_id AND t.status = 'active'
                WHERE s.secret_hash = presented_sign_in() AND s.ended_at IS NULL AND s.expires_at > {$time}
                    AND s.tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid
            \$\$;
            SQL);
    }
};
