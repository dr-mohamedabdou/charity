<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The scanner works for all organizations, but row-level security shows it none without knowing its ID. */
return new class extends Migration
{
    public function up(): void
    {
        $scanner = '"'.str_replace('"', '""', (string) config('database.connections.pgsql_scanner.username')).'"';

        // IDs only. Runs as the owner, for whom row-level security of tenants is not forced. Inactive ones
        // too: their files must not wait until they are active again.
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION public.list_tenants_for_scanning() RETURNS SETOF uuid
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp
                AS 'SELECT id FROM public.tenants ORDER BY id';
            REVOKE ALL ON FUNCTION public.list_tenants_for_scanning() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION public.list_tenants_for_scanning() TO {$scanner};
            SQL);
    }

    /** Refuses whatever the migration before it refuses, so that a rollback does not stop between them. */
    public function down(): void
    {
        DB::beginTransaction();

        try {
            (require __DIR__.'/2027_01_04_000001_create_document_tables.php')->down();
        } finally {
            DB::rollBack();
        }

        DB::unprepared('DROP FUNCTION public.list_tenants_for_scanning()');
    }
};
