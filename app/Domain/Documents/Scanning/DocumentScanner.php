<?php

namespace App\Domain\Documents\Scanning;

use App\Domain\Documents\DocumentStore;
use App\Domain\Documents\DocumentUnreadable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Has waiting files scanned and saves the results, for all organizations one after the other. It uses its own database
 * role, which can do nothing else. While a file is scanned, no transaction is open.
 */
class DocumentScanner
{
    public const ATTEMPTS = 5;

    /** Between attempts that failed: together about a day. */
    private const PAUSES = "(array[5, 60, 360, 960])[tries.count] * interval '1 minute'";

    /** So that one organization with many files does not make the others wait. */
    private const AT_A_TIME = 5;

    public function __construct(private readonly DocumentStore $store, private readonly ClamAv $scanner) {}

    /**
     * New files and those worth another attempt.
     *
     * @param  bool  $again  Also those that failed too often.
     * @return int|null How many were scanned, or null if another process is at it.
     */
    public function scanWaiting(int $seconds, bool $again = false): ?int
    {
        $due = "state = 'waiting' or (state = 'failed' and ".($again ? 'true' : 'tries.count < '.self::ATTEMPTS.' and tries.last < now() - '.self::PAUSES).')';

        return $this->alone('waiting', fn () => $this->scan($due, $seconds));
    }

    /** Clean files of the last 30 days once more, because newer signatures may find what was missed. */
    public function scanRecent(int $seconds): ?int
    {
        return $this->alone('recent', fn () => $this->scan("state = 'clean' and d.created_at > now() - interval '30 days' and tries.last < now() - interval '12 hours'", $seconds));
    }

    private function scan(string $due, int $seconds): int
    {
        $until = microtime(true) + $seconds;
        $evidence = null;
        $checked = 0;
        // Not twice in one run, even if the result makes it due again.
        $seen = [];

        do {
            $before = count($seen);

            foreach ($this->tenants() as $tenant) {
                foreach ($this->due($tenant, $due, $seen) as $document) {
                    if (microtime(true) >= $until) {
                        return count($seen);
                    }

                    // Only if there is something to do, and again after a while: its signatures may be new, or gone.
                    if (microtime(true) - $checked > 600) {
                        $evidence = $this->scanner->ensureTrustworthy();
                        $checked = microtime(true);
                    }

                    $seen[] = $document->id;
                    $this->scanOne($document, $evidence);
                }
            }
        } while (count($seen) > $before);

        return count($seen);
    }

    private function scanOne(object $document, array $evidence): void
    {
        $scan = $this->result($document);
        $row = [
            'tenant_id' => $document->tenant_id, 'document_id' => $document->id, 'result' => $scan->result, 'finding' => $scan->finding, ...$evidence,
            // DocumentStore has compared it with the bytes that were read.
            'sha256' => $document->sha256,
        ];
        $this->within($document->tenant_id, fn (Connection $database) => $database->table('document_scans')->insert($row));

        if ($scan->result !== ScanResult::CLEAN) {
            Log::channel('security')->warning("financial_document.{$scan->result}", ['tenant_id' => $document->tenant_id, 'entity_type' => 'financial_document', 'entity_id' => $document->id]);
        }

        if ($scan->result === ScanResult::INFECTED) {
            $this->removeUseless($document->tenant_id);
        }
    }

    private function result(object $document): ScanResult
    {
        try {
            $bytes = $this->store->read($document->tenant_id, $document->id, $document->encryption_key, $document->sha256);
        } catch (DocumentUnreadable $e) {
            Log::error($e->getMessage());

            return new ScanResult(ScanResult::FAILED);
        }

        return $this->scanner->scan($bytes);
    }

    /**
     * Deletes the bytes of files that were never clean: infected ones at once, others that cannot be scanned after a
     * week. The records stay. One that was clean before is kept, though nobody can open it: it may be evidence, and the finding wrong.
     */
    public function removeUseless(?string $only = null): void
    {
        foreach ($only === null ? $this->tenants() : [$only] as $tenant) {
            $useless = $this->within($tenant, fn (Connection $database) => $database->select(<<<'SQL'
                select s.document_id, min(s.result) as result from document_scans s
                where not exists (select 1 from document_scans c where c.tenant_id = s.tenant_id and c.document_id = s.document_id and c.result = 'clean')
                    and (s.result = 'infected' or (s.result = 'unscannable' and s.scanned_at < now() - interval '7 days'))
                group by s.document_id
                SQL));

            foreach ($useless as $document) {
                if ($this->store->delete($tenant, $document->document_id)) {
                    Log::channel('security')->info('financial_document.contents_deleted', ['tenant_id' => $tenant, 'entity_type' => 'financial_document', 'entity_id' => $document->document_id, 'reason' => $document->result]);
                }
            }
        }
    }

    /** Says in the log, at most every 15 minutes, that files wait in vain. */
    public function reportUnavailable(ScannerUnavailable $reason): void
    {
        if (Cache::add('documents.scanner_unavailable', true, now()->addMinutes(15))) {
            Log::channel('security')->warning('document_scanner.unavailable', ['reason' => $reason->getMessage()]);
        }
    }

    /** @return list<object> */
    private function due(string $tenant, string $due, array $seen): array
    {
        return $this->within($tenant, fn (Connection $database) => $database->select(<<<SQL
            select d.id, d.tenant_id, d.encryption_key, d.sha256
            from documents d join document_states s on s.tenant_id = d.tenant_id and s.document_id = d.id
            cross join lateral (select count(*)::int as count, max(scanned_at) as last from document_scans a where a.tenant_id = d.tenant_id and a.document_id = d.id) tries
            where ({$due}) and d.id <> all (?::uuid[]) order by d.created_at, d.id limit ?
            SQL, ['{'.implode(',', $seen).'}', self::AT_A_TIME]));
    }

    /** @return list<string> */
    private function tenants(): array
    {
        return array_column($this->database()->select('select id from list_tenants_for_scanning() as id'), 'id');
    }

    private function within(string $tenant, Closure $callback): mixed
    {
        return $this->database()->transaction(function (Connection $database) use ($tenant, $callback) {
            $database->select("select set_config('app.current_tenant_id', ?, true)", [$tenant]);

            return $callback($database);
        });
    }

    /** One process at a time for each kind of work, so that a nightly run does not hold up new files. */
    private function alone(string $work, Closure $callback): ?int
    {
        $lock = "documents:{$work}";

        if (! $this->database()->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', [$lock])) {
            return null;
        }

        try {
            return $callback();
        } finally {
            $this->database()->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
        }
    }

    private function database(): Connection
    {
        return DB::connection('pgsql_scanner');
    }
}
