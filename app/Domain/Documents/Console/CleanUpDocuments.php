<?php

namespace App\Domain\Documents\Console;

use App\Domain\Documents\DocumentStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Sets aside files of uploads that failed before their record was saved, and deletes them a month later.
 *
 * After going back to a backup, files uploaded since then look the same. So this stops if the database is not the one
 * that the files belong to, or if a file had a record before, which only an older copy of the same database explains.
 */
class CleanUpDocuments extends Command
{
    /** More than failed uploads can explain. */
    private const LIMIT = 100;

    protected $signature = 'documents:clean-up
        {--accept-database : Confirm that the files belong to the present database (once, and after comparing them after a restore)}
        {--leftovers= : Confirm that exactly this many files without a record are leftovers, if there are more than 100}';

    protected $description = 'Remove files left by failed uploads (needs the scanner\'s database connection)';

    public function handle(DocumentStore $store): int
    {
        $database = DB::connection('pgsql_scanner')->scalar("select concat_ws('/', (select system_identifier from pg_control_system()),
            (select timeline_id from pg_control_checkpoint()), (select oid from pg_database where datname = current_database()))");

        $files = $store->filesOlderThan(now()->subDay()->getTimestamp());

        if ($this->option('accept-database')) {
            $store->rememberDatabase($database);
            // From now on, those without a record are leftovers.
            // The new ones too, or their mark would stop the next run.
            array_map(fn (array $file) => $store->markRecorded(...[...$file, $this->hasRecord(...$file)]), $store->filesOlderThan(PHP_INT_MAX));
            $this->info('The files belong to this database. Nothing was deleted.');

            return self::SUCCESS;
        }

        if ($store->rememberedDatabase() !== $database) {
            $this->error('Nothing was deleted: it is not confirmed that these files belong to this database. See docs/documents.md.');

            return self::FAILURE;
        }

        $left = array_values(array_filter($files, fn (array $file) => ! $this->hasRecord(...$file)));
        $lost = array_filter($left, fn (array $file) => $store->hadRecord(...$file));

        if ($lost !== []) {
            $this->error('Nothing was deleted: '.count($lost).' files had a record before, so this is an older copy of the database. See docs/documents.md.');

            return self::FAILURE;
        }

        if (count($left) > self::LIMIT && $this->option('leftovers') !== (string) count($left)) {
            $this->error('Nothing was deleted: '.count($left).' files have no record, which failed uploads cannot explain. If they are leftovers, confirm it with --leftovers='.count($left).'. See docs/documents.md.');

            return self::FAILURE;
        }

        $stuck = 0;

        foreach ($left as [$tenant, $document]) {
            $entity = ['tenant_id' => $tenant, 'entity_type' => 'document_file', 'entity_id' => $document];

            try {
                $store->setAside($tenant, $document);
                Log::channel('security')->info('document_file.set_aside', $entity);
            } catch (RuntimeException) {
                // The others must not wait for that.
                Log::channel('security')->warning('document_file.not_set_aside', $entity);
                $stuck++;
            }
        }

        // Also those that the scanner has not seen yet.
        array_map(fn (array $file) => $store->markRecorded(...$file), array_udiff($files, $left, fn (array $a, array $b) => $a <=> $b));
        $deleted = $store->deleteSetAside(now()->subDays(30)->getTimestamp());
        $this->info('Set aside: '.(count($left) - $stuck).". Deleted after a month: {$deleted}.");

        if ($stuck > 0) {
            $this->error("Files that this user cannot move: {$stuck}. The security log names them.");

            return self::FAILURE;
        }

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
