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

    /** @return int How many deletions are not complete: the file is still there, or the list does not name it. */
    public function erase(): int
    {
        $failed = 0;
        $listed = $this->listed();

        foreach ($this->tenants() as $tenant) {
            $due = $this->within($tenant, fn (Connection $database) => $database->select('select document_id, kind from document_erasures_due d
                where not exists (select 1 from document_erasures e where e.tenant_id = d.tenant_id and e.document_id = d.document_id)'));
            $erased = $this->within($tenant, fn (Connection $database) => $database->select('select document_id, null as kind from document_erasures'));
            // Whatever a run before could not finish, a restore of the files brought back, or the list lost.
            $left = array_filter($erased, fn (object $document) => ! $this->store->isGone($tenant, $document->document_id)
                || ($listed !== null && ! isset($listed["{$tenant}/{$document->document_id}"])));
            // Nobody knows whether it names them.
            $failed += (int) ($listed === null && $erased !== [] && $left === []);

            foreach ([...$due, ...$left] as $document) {
                $failed += (int) ! $this->eraseOne($tenant, $document->document_id, $document->kind);
            }
        }

        return $failed;
    }

    /**
     * What going back to a backup brought back of those on the list.
     *
     * @return array{listed: int, back: list<array{string, string}>, code: string} The code changes with the documents.
     */
    public function broughtBack(): array
    {
        $entries = array_values(array_unique($this->list->entries(isComplete: true), SORT_REGULAR));

        $back = array_values(array_filter($entries, fn (array $entry) => ! $this->store->isGone(...$entry)
            || $this->within($entry[0], fn (Connection $database) => $database->select('select 1 from documents d where id = ? and not exists (select 1 from document_erasures e where e.tenant_id = d.tenant_id and e.document_id = d.id)', [$entry[1]])) !== []));
        sort($back);

        return ['listed' => count($entries), 'back' => $back, 'code' => count($back).'-'.substr(hash('sha256', json_encode($back)), 0, 8)];
    }

    /** Once more, and says so in a database that does not know it. Holds do not matter: the file was deleted before. */
    public function eraseAgain(string $tenant, string $document): void
    {
        $this->within($tenant, fn (Connection $database) => $database->affectingStatement(<<<'SQL'
            insert into document_erasures (tenant_id, document_id, kind) select tenant_id, id, 'listed' from documents where id = ? on conflict do nothing
            SQL, [$document]));
        $this->store->delete($tenant, $document);
        Log::channel('security')->info('financial_document.contents_deleted', [...$this->entity($tenant, $document), 'reason' => 'listed']);
    }

    /** @return array<string, int>|null Null if it cannot be read. */
    private function listed(): ?array
    {
        try {
            return $this->list->names();
        } catch (RuntimeException $e) {
            if (Cache::add('documents.list_unusable', true, now()->addMinutes(15))) {
                Log::channel('security')->warning('document_deletion_list.unusable', ['reason' => $e->getMessage()]);
            }

            return null;
        }
    }

    private function eraseOne(string $tenant, string $document, ?string $kind): bool
    {
        try {
            // Before it is final, because a setting may be wrong.
            $this->list->ensureUsable();

            // From here on nobody can bring it back or put it on hold. Only then does it go onto the list, and only then is the
            // file deleted. If the server stops in between, or something fails, the next run makes up for it.
            if ($kind !== null) {
                $this->within($tenant, fn (Connection $database) => $database->affectingStatement(
                    'insert into document_erasures (tenant_id, document_id, kind) values (?, ?, ?) on conflict do nothing', [$tenant, $document, $kind]));
            }

            $this->list->add($tenant, $document);

            if ($this->store->delete($tenant, $document)) {
                Log::channel('security')->info('financial_document.contents_deleted', [...$this->entity($tenant, $document), 'reason' => $kind ?? 'made_up_for']);
            }
        } catch (QueryException $e) {
            // Brought back or put on hold a moment ago.
            return $e->getCode() === self::CHECK_VIOLATION ? true : throw $e;
        } catch (RuntimeException $e) {
            // The others must not wait for that.
            if (Cache::add("documents.not_erased.{$document}", true, now()->addMinutes(15))) {
                Log::channel('security')->warning('financial_document.contents_not_deleted', [...$this->entity($tenant, $document), 'reason' => $e->getMessage()]);
            }

            return false;
        }

        return true;
    }

    private function entity(string $tenant, string $document): array
    {
        return ['tenant_id' => $tenant, 'entity_type' => 'financial_document', 'entity_id' => $document];
    }
}
