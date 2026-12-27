<?php

namespace App\Domain\Documents\Console;

use App\Domain\Documents\DocumentKeyUnavailable;
use App\Domain\Documents\DocumentStore;
use App\Domain\Documents\DocumentUnreadable;
use App\Domain\Documents\Scanning\WorksAsScanner;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;

/** Compares the records with the files. Changes nothing. */
class CheckDocuments extends Command
{
    use WorksAsScanner;

    /** Whose file is deleted already, or can be at any moment, because it never was clean. */
    private const EXPECTED = <<<'SQL'
        select d.id, d.encryption_key, d.sha256 from documents d join document_states s on s.tenant_id = d.tenant_id and s.document_id = d.id
        where s.state <> 'deleted' and not exists (select 1 from document_erasures_due e where e.tenant_id = d.tenant_id and e.document_id = d.id)
            and (not exists (select 1 from document_scans u where u.tenant_id = d.tenant_id and u.document_id = d.id and u.result in ('infected', 'unscannable'))
                or exists (select 1 from document_scans c where c.tenant_id = d.tenant_id and c.document_id = d.id and c.result = 'clean'))
        SQL;

    protected $signature = 'documents:check {--contents : Also decrypt each file and compare it with its checksum}';

    protected $description = 'Compare the records of documents with their files (needs the scanner\'s database connection)';

    public function handle(DocumentStore $store): int
    {
        $known = $bad = [];
        $checked = 0;

        foreach ($this->tenants() as $tenant) {
            // All of them, also those whose file may be gone. Their files are no strangers.
            foreach ($this->within($tenant, fn (Connection $database) => $database->select('select id from documents')) as $document) {
                $known["{$tenant}/{$document->id}"] = true;
            }

            foreach ($this->within($tenant, fn (Connection $database) => $database->select('select document_id from document_erasures')) as $document) {
                if (! $store->isGone($tenant, $document->document_id)) {
                    $bad[] = 'not deleted';
                    $this->line("not deleted: {$tenant}/{$document->document_id}");
                }
            }

            // After a restore, the database may not know that someone wanted to keep one of them.
            $due = $this->within($tenant, fn (Connection $database) => $database->select('select document_id, kind from document_erasures_due d
                where not exists (select 1 from document_erasures e where e.tenant_id = d.tenant_id and e.document_id = d.document_id)'));
            array_map(fn (object $document) => $this->line("the next run of documents:scan deletes ({$document->kind}): {$tenant}/{$document->document_id}"), $due);

            foreach ($this->within($tenant, fn (Connection $database) => $database->select(self::EXPECTED)) as $document) {
                $checked++;

                try {
                    $problem = $this->problem($store, $tenant, $document);
                } catch (DocumentKeyUnavailable $e) {
                    $this->error($e->getMessage());

                    return self::FAILURE;
                }

                // Unless it was deleted meanwhile.
                if ($problem !== null && $this->within($tenant, fn (Connection $database) => $database->select(self::EXPECTED.' and d.id = ?', [$document->id])) !== []) {
                    $bad[] = $problem;
                    $this->line("{$problem}: {$tenant}/{$document->id}");
                    Log::channel('security')->warning("document_file.{$problem}", ['tenant_id' => $tenant, 'entity_type' => 'financial_document', 'entity_id' => $document->id]);
                }
            }
        }

        $strangers = array_filter($store->filesOlderThan(PHP_INT_MAX), fn (array $file) => ! isset($known[strtolower(implode('/', $file))]));
        array_map(fn (array $file) => $this->line('without a record: '.implode('/', $file)), $strangers);
        $this->info("Checked: {$checked}. Problems: ".count($bad).'. Files without a record: '.count($strangers).'.');

        return $bad === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @throws DocumentKeyUnavailable */
    private function problem(DocumentStore $store, string $tenant, object $document): ?string
    {
        if (! $store->exists($tenant, $document->id)) {
            return 'missing';
        }

        if ($this->option('contents')) {
            try {
                $store->read($tenant, $document->id, $document->encryption_key, $document->sha256);
            } catch (DocumentKeyUnavailable $e) {
                throw $e;
            } catch (DocumentUnreadable) {
                return 'damaged';
            }
        }

        return null;
    }
}
