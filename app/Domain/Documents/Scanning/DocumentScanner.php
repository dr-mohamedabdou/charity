<?php

namespace App\Domain\Documents\Scanning;

use App\Domain\Documents\DocumentKeyUnavailable;
use App\Domain\Documents\DocumentStore;
use App\Domain\Documents\DocumentUnreadable;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Has waiting files scanned and saves the results, for all organizations one after the other. It uses its own database
 * role, which can do nothing else. While a file is scanned, no transaction is open.
 */
class DocumentScanner
{
    public const ATTEMPTS = 5;

    /** Between attempts that failed: together about a day. */
    private const PAUSES = "(array[5, 60, 360, 960])[tries.count] * interval '1 minute'";

    public function __construct(private readonly DocumentStore $store, private readonly ClamAv $scanner) {}

    /** Whether everything is there that a scan needs. Returns the scanner's version. */
    public function check(): string
    {
        $this->tenants();

        return $this->evidence()['scanner'];
    }

    /**
     * New files and those worth another attempt.
     *
     * @param  bool  $again  Also those that failed too often, or that the scanner could not look into.
     * @return int|null How many were scanned, or null if another process is at it.
     */
    public function scanWaiting(int $seconds, bool $again = false): ?int
    {
        // Quickly leaves out what has a result, because this looks at every document each time.
        $open = $again ? 'true' : "not exists (select 1 from document_scans r where r.tenant_id = d.tenant_id and r.document_id = d.id and r.result <> 'failed')";
        $due = "state = 'waiting' or ".($again ? "state in ('failed', 'unscannable')"
            : "(state = 'failed' and tries.count < ".self::ATTEMPTS.' and tries.last < now() - '.self::PAUSES.')');

        return $this->alone('waiting', fn () => $this->scan('waiting', "{$open} and ({$due})", $seconds));
    }

    /** Files of the last 30 days once more, because newer signatures may find what was missed. */
    public function scanRecent(int $seconds): ?int
    {
        // Those that wait longest first. By age, a night without enough time would always scan the same ones.
        return $this->alone('recent', fn () => $this->scan('recent', "state in ('clean', 'unscannable') and d.created_at > now() - interval '30 days' and tries.last < now() - interval '12 hours'", $seconds, 'tries.last'));
    }

    /** One file of each organization in turn, also from one run to the next, so that nobody has to wait for all files of another. */
    private function scan(string $work, string $due, int $seconds, string $order = 'd.created_at'): int
    {
        $until = now()->addSeconds($seconds);
        $evidence = $checked = null;
        $scanned = 0;
        // Not twice in one run, even if the result makes it due again.
        $seen = [];
        $last = (string) Cache::get("documents.served_last.{$work}");
        $tenants = $this->tenants();
        $queue = [...array_filter($tenants, fn (string $tenant) => $tenant > $last), ...array_filter($tenants, fn (string $tenant) => $tenant <= $last)];

        $reached = [];

        while ($queue !== [] && now()->lt($until)) {
            $tenant = array_shift($queue);
            // Before looking, also if there is nothing to do. Otherwise the next run would begin at the same place and get no further.
            Cache::forever("documents.served_last.{$work}", $tenant);
            $reached[$tenant] = true;
            $document = $this->next($tenant, $due, $seen[$tenant] ?? [], $order);

            if ($document === null) {
                continue;
            }

            // Only if there is something to do, and again after a while: its signatures may be new, or gone.
            if ($checked === null || $checked->lt(now()->subMinutes(10))) {
                $evidence = $this->evidence();
                $checked = now();
            }

            $queue[] = $tenant;
            $seen[$tenant][] = $document->id;
            $scanned += (int) $this->scanOne($document, $evidence);
        }

        // New files that are left are next within a minute. Those of the nightly run have to wait for another night.
        $isLeft = fn (string $tenant) => $this->next($tenant, $due, $seen[$tenant] ?? [], $order) !== null;

        if (count($reached) < count($tenants) || ($work === 'recent' && collect($queue)->contains($isLeft))) {
            $this->warn('document_scanner.out_of_time', ['work' => $work]);
        }

        return $scanned;
    }

    /** @return array{scanner: string, signatures_at: CarbonImmutable} */
    private function evidence(): array
    {
        try {
            $this->store->ensureUsable();
        } catch (RuntimeException $e) {
            throw new ScannerUnavailable($e->getMessage(), previous: $e);
        }

        return $this->scanner->ensureTrustworthy();
    }

    private function scanOne(object $document, array $evidence): bool
    {
        $this->store->markRecorded($document->tenant_id, $document->id);

        // Deleted after a week. Nothing is left to scan.
        if ($document->state === ScanResult::UNSCANNABLE && ! $this->store->exists($document->tenant_id, $document->id)) {
            return false;
        }

        try {
            $scan = $this->result($document);
        } catch (DocumentKeyUnavailable $e) {
            // Not the fault of the file, so it does not use up an attempt.
            $this->warn('document_scanner.key_unavailable', ['reason' => $e->getMessage()]);

            return false;
        }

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

        return true;
    }

    private function result(object $document): ScanResult
    {
        try {
            $bytes = $this->store->read($document->tenant_id, $document->id, $document->encryption_key, $document->sha256);
        } catch (DocumentKeyUnavailable $e) {
            throw $e;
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
                $entity = ['tenant_id' => $tenant, 'entity_type' => 'financial_document', 'entity_id' => $document->document_id];

                try {
                    if ($this->store->delete($tenant, $document->document_id)) {
                        Log::channel('security')->info('financial_document.contents_deleted', [...$entity, 'reason' => $document->result]);
                    }
                } catch (RuntimeException) {
                    // Nobody can open it anyway. The others must not wait for that.
                    $this->warn('financial_document.contents_not_deleted', $entity);
                }
            }
        }
    }

    /** Files wait in vain. */
    public function reportUnavailable(ScannerUnavailable $reason): void
    {
        $this->warn('document_scanner.unavailable', ['reason' => $reason->getMessage()]);
    }

    /** Something that nobody expected. The other log has the details. */
    public function reportCrash(Throwable $reason): void
    {
        $this->warn('document_scanner.crashed', ['error' => $reason::class]);
    }

    /** At most every 15 minutes for the same thing, because this runs every minute. */
    private function warn(string $event, array $details): void
    {
        if (Cache::add('documents.warned.'.sha1($event.json_encode($details)), true, now()->addMinutes(15))) {
            Log::channel('security')->warning($event, $details);
        }
    }

    private function next(string $tenant, string $due, array $seen, string $order): ?object
    {
        return $this->within($tenant, fn (Connection $database) => $database->selectOne(<<<SQL
            select d.id, d.tenant_id, d.encryption_key, d.sha256, s.state
            from documents d join document_states s on s.tenant_id = d.tenant_id and s.document_id = d.id
            cross join lateral (select count(*)::int as count, max(scanned_at) as last from document_scans a where a.tenant_id = d.tenant_id and a.document_id = d.id) tries
            where ({$due}) and d.id <> all (?::uuid[]) order by {$order}, d.id limit 1
            SQL, ['{'.implode(',', $seen).'}']));
    }

    /** @return list<string> */
    private function tenants(): array
    {
        return array_column($this->database()->select('select id from list_tenants_for_scanning() as id'), 'id');
    }

    private function within(string $tenant, Closure $callback): mixed
    {
        return $this->database()->transaction(function (Connection $database) use ($tenant, $callback) {
            // Compiling these short queries takes longer than running them.
            $database->select("select set_config('app.current_tenant_id', ?, true), set_config('jit', 'off', true)", [$tenant]);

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
