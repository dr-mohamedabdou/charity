<?php

namespace App\Domain\Documents\Console;

use App\Domain\Documents\DocumentStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Deletes files of uploads that failed before their record was saved.
 *
 * After going back to a backup, files uploaded since then look the same. So this remembers the database that the
 * files belong to, and stops if it is another one.
 */
class CleanUpDocuments extends Command
{
    /** More than failed uploads can explain. */
    private const LIMIT = 100;

    protected $signature = 'documents:clean-up
        {--accept-database : Confirm that the files belong to the present database (once, and after comparing them after a restore)}';

    protected $description = 'Delete files left by failed uploads (needs the scanner\'s database connection)';

    public function handle(DocumentStore $store): int
    {
        $database = DB::connection('pgsql_scanner')->scalar("select concat_ws('/', (select system_identifier from pg_control_system()),
            (select timeline_id from pg_control_checkpoint()), (select oid from pg_database where datname = current_database()))");

        if ($this->option('accept-database')) {
            $store->rememberDatabase($database);
            $this->info('The files belong to this database. Nothing was deleted.');

            return self::SUCCESS;
        }

        if ($store->rememberedDatabase() !== $database) {
            $this->error('Nothing was deleted: it is not confirmed that these files belong to this database. See docs/documents.md.');

            return self::FAILURE;
        }

        $left = array_values(array_filter($store->filesOlderThan(now()->subDay()->getTimestamp()), fn (array $file) => ! $this->hasRecord(...$file)));

        if (count($left) > self::LIMIT) {
            $this->error('Nothing was deleted: '.count($left).' files have no record, which failed uploads cannot explain. See docs/documents.md.');

            return self::FAILURE;
        }

        foreach ($left as [$tenant, $document]) {
            $store->delete($tenant, $document);
            Log::channel('security')->info('document_file.removed', ['tenant_id' => $tenant, 'entity_type' => 'document_file', 'entity_id' => $document]);
        }

        $this->info('Deleted: '.count($left).'.');

        return self::SUCCESS;
    }

    private function hasRecord(string $tenant, string $document): bool
    {
        return DB::connection('pgsql_scanner')->transaction(function ($database) use ($tenant, $document) {
            $database->select("select set_config('app.current_tenant_id', ?, true)", [$tenant]);

            return $database->scalar('select count(*) from documents where id = ?', [$document]) > 0;
        });
    }
}
