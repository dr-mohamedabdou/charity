<?php

namespace App\Domain\Documents\Console;

use App\Domain\Documents\DeletionList;
use App\Domain\Documents\DocumentKeyUnavailable;
use App\Domain\Documents\DocumentStore;
use App\Domain\Documents\DocumentUnreadable;
use App\Domain\Documents\Scanning\DocumentScanner;
use App\Domain\Documents\Scanning\WorksAsScanner;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Compares the records with the files. Changes nothing. */
class CheckDocuments extends Command
{
    use WorksAsScanner;

    /** Whose file is deleted already, or can be at any moment, because it never was clean. */
    private const EXPECTED = <<<'SQL'
        select d.id, d.encryption_key, d.sha256 from documents d join document_states s on s.tenant_id = d.tenant_id and s.document_id = d.id
        where s.state <> 'deleted' and not exists (select 1 from document_erasures_due e where e.tenant_id = d.tenant_id and e.document_id = d.id)
            and (exists (select 1 from document_scans c where c.tenant_id = d.tenant_id and c.document_id = d.id and c.result = 'clean')
                or not exists (select 1 from document_scans u where u.tenant_id = d.tenant_id and u.document_id = d.id and (u.result = 'infected'
                    or (u.result = 'unscannable' and u.scanned_at < now() - interval '7 days' and not exists (
                        -- A hold that came in time keeps it. Before a later one, it may have been deleted.
                        select 1 from financial_transaction_documents l
                        join financial_document_hold_states h on h.tenant_id = l.tenant_id and h.financial_transaction_id = l.financial_transaction_id
                        where l.tenant_id = d.tenant_id and l.document_id = d.id and u.scanned_at + interval '7 days' > (select max(p.created_at) from financial_document_holds p
                            where p.tenant_id = l.tenant_id and p.financial_transaction_id = l.financial_transaction_id and p.step = 'placed'))))))
        SQL;

    protected $signature = 'documents:check {--contents : Also decrypt each file and compare it with its checksum}';

    protected $description = 'Compare the records of documents with their files (needs the scanner\'s database connection)';

    public function handle(DocumentStore $store, DeletionList $list): int
    {
        $known = $bad = [];
        $checked = 0;

        try {
            $unfinished = $this->unfinished($store, $list->names());

            // Another program may be in the middle of it.
            if ($unfinished !== []) {
                sleep(1);
                $unfinished = array_intersect_key($this->unfinished($store, $list->names()), $unfinished);
            }
        } catch (RuntimeException $e) {
            $e instanceof QueryException && throw $e;
            $bad[] = 'list';
            $this->error($e->getMessage());
            $unfinished = $this->unfinished($store, null);
        }

        foreach ($unfinished as [$problem, $tenant, $document]) {
            $bad[] = $this->report($problem, $tenant, $document);
        }

        foreach ($this->tenants() as $tenant) {
            // All of them, also those whose file may be gone. Their files are no strangers.
            foreach ($this->within($tenant, fn (Connection $database) => $database->select('select id from documents')) as $document) {
                $known["{$tenant}/{$document->id}"] = true;
            }

            // After a restore, the database may not know that someone wanted to keep one of them, or that one was found clean.
            $due = $this->within($tenant, fn (Connection $database) => $database->select('select document_id, kind from document_erasures_due d
                where not exists (select 1 from document_erasures e where e.tenant_id = d.tenant_id and e.document_id = d.document_id)'));
            $useless = $this->within($tenant, fn (Connection $database) => $database->select('select document_id, min(result) as kind from ('.DocumentScanner::USELESS.' group by l.financial_transaction_id, s.document_id) u group by document_id'));
            $due = [...$due, ...array_filter($useless, fn (object $document) => ! $store->isGone($tenant, $document->document_id))];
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
                    $bad[] = $this->report($problem, $tenant, $document->id);
                }
            }
        }

        $strangers = array_filter($store->filesOlderThan(PHP_INT_MAX), fn (array $file) => ! isset($known[strtolower(implode('/', $file))]));
        array_map(fn (array $file) => $this->line('without a record: '.implode('/', $file)), $strangers);
        $this->info("Checked: {$checked}. Problems: ".count($bad).'. Files without a record: '.count($strangers).'.');

        return $bad === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Deletions that were recorded, but the file is there, or not on the list.
     *
     * @param  array<string, int>|null  $listed  Null if the list cannot be read.
     * @return array<string, array{string, string, string}>
     */
    private function unfinished(DocumentStore $store, ?array $listed): array
    {
        $unfinished = [];

        foreach ($this->tenants() as $tenant) {
            foreach ($this->within($tenant, fn (Connection $database) => $database->select('select document_id from document_erasures')) as $document) {
                $id = "{$tenant}/{$document->document_id}";
                $problem = match (true) {
                    ! $store->isGone($tenant, $document->document_id) => 'not_deleted',
                    $listed !== null && ! isset($listed[$id]) => 'not_listed',
                    default => null,
                };

                if ($problem !== null) {
                    $unfinished[$id] = [$problem, $tenant, $document->document_id];
                }
            }
        }

        return $unfinished;
    }

    private function report(string $problem, string $tenant, string $document): string
    {
        $this->line(str_replace('_', ' ', $problem).": {$tenant}/{$document}");
        Log::channel('security')->warning("document_file.{$problem}", ['tenant_id' => $tenant, 'entity_type' => 'financial_document', 'entity_id' => $document]);

        return $problem;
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
