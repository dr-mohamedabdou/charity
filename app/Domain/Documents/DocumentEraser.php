<?php

namespace App\Domain\Documents;

use App\Domain\Documents\Scanning\WorksAsScanner;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Deletes the bytes of documents once people decided it: two for a permanent deletion, or the uploader who removed one
 * from a draft 30 days ago. The records stay. PostgreSQL checks each time that it was decided, and that nothing holds it.
 */
class DocumentEraser
{
    use WorksAsScanner;

    private const CHECK_VIOLATION = '23514';

    public function __construct(private readonly DocumentStore $store, private readonly DeletionList $list) {}

    /** @return int How many files were deleted. */
    public function erase(): int
    {
        $erased = 0;

        foreach ($this->tenants() as $tenant) {
            $due = $this->within($tenant, fn (Connection $database) => $database->select(<<<'SQL'
                select document_id, kind from document_erasures_due d where not exists (select 1 from document_erasures e where e.tenant_id = d.tenant_id and e.document_id = d.document_id)
                union all select document_id, kind from document_erasures
                SQL));

            foreach ($due as $document) {
                $erased += (int) $this->eraseOne($tenant, $document->document_id, $document->kind);
            }
        }

        return $erased;
    }

    /**
     * After going back to a backup: deletes everything on the list once more, and says so in a database that does not know it.
     *
     * @return array{listed: int, files: int, records: int}
     */
    public function eraseListed(): array
    {
        $entries = array_unique($this->list->entries(), SORT_REGULAR);
        $counts = ['listed' => count($entries), 'files' => 0, 'records' => 0];

        foreach ($entries as [$tenant, $document]) {
            $counts['records'] += $this->within($tenant, fn (Connection $database) => $database->affectingStatement(<<<'SQL'
                insert into document_erasures (tenant_id, document_id, kind) select tenant_id, id, 'listed' from documents where id = ? on conflict do nothing
                SQL, [$document]));
            $counts['files'] += (int) $this->store->delete($tenant, $document);
        }

        return $counts;
    }

    private function eraseOne(string $tenant, string $document, string $kind): bool
    {
        $entity = ['tenant_id' => $tenant, 'entity_type' => 'financial_document', 'entity_id' => $document];

        try {
            $hadFile = $this->within($tenant, function (Connection $database) use ($tenant, $document, $kind) {
                // Its lock lasts until the file is gone, so nobody brings the document back in between. If the file
                // cannot be deleted, this is undone. If the server stops in between, the next run makes up for it.
                $isNew = $database->table('document_erasures')->where('document_id', $document)->doesntExist();

                if ($isNew) {
                    $database->affectingStatement('insert into document_erasures (tenant_id, document_id, kind) values (?, ?, ?) on conflict do nothing', [$tenant, $document, $kind]);
                } elseif (! $this->store->exists($tenant, $document)) {
                    return false;
                }

                $this->list->add($tenant, $document);

                return $this->store->delete($tenant, $document);
            });
        } catch (QueryException $e) {
            // Brought back or put on hold a moment ago.
            return $e->getCode() === self::CHECK_VIOLATION ? false : throw $e;
        } catch (RuntimeException $e) {
            // The others must not wait for that.
            if (Cache::add("documents.not_erased.{$document}", true, now()->addMinutes(15))) {
                Log::channel('security')->warning('financial_document.contents_not_deleted', [...$entity, 'reason' => $e->getMessage()]);
            }

            return false;
        }

        if ($hadFile) {
            Log::channel('security')->info('financial_document.contents_deleted', [...$entity, 'reason' => $kind]);
        }

        return $hadFile;
    }
}
