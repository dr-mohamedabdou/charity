<?php

namespace App\Domain\Documents\Services;

use App\Domain\Documents\DocumentStore;
use App\Domain\Documents\DocumentUnreadable;
use App\Domain\Documents\DownloadRefused;
use App\Domain\Documents\Models\Document;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\SocialAssessment\Services\ChecksInput;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/** Who sees and opens which document. Only clean files are ever opened, and never without a record of it. */
class DocumentAccess
{
    use ChecksInput;

    public const VIEW = 'financial_documents.view';

    public const VIEW_SENSITIVE = 'financial_documents.view_sensitive';

    public const ACCEPT = 'financial_documents.accept';

    public const DELETE = 'financial_documents.delete';

    private const CHECK_VIOLATION = '23514';

    public function __construct(
        private readonly DocumentStore $store,
        private readonly SecurityLog $securityLog,
        private readonly AccessControl $access,
    ) {}

    /** All documents of a transaction, also those that this user cannot open. */
    public function list(User $actor, FinancialTransaction $transaction): array
    {
        $rights = $this->rights($actor, $transaction);
        $this->ensureAllowed($rights['ordinary']);

        return $this->described($transaction)->get()->map(fn (Document $document) => $this->present($actor, $rights, $transaction, $document))->all();
    }

    public function describe(User $actor, Document $document): array
    {
        $transaction = $this->transactionOf($document);

        return $this->present($actor, $this->rights($actor, $transaction), $transaction, $this->described($transaction)->findOrFail($document->id));
    }

    /**
     * The bytes. Whoever calls this sends them only after the transaction is committed, and with it the record of the download.
     *
     * @throws DownloadRefused
     */
    public function download(User $actor, Document $document): string
    {
        if (! $this->mayOpen($actor, $document)) {
            $this->refuse($actor, $document, 'You may not open this document.', 403);
        }

        $state = DB::table('document_states')->where('document_id', $document->id)->value('state');

        if ($state !== 'clean') {
            $this->refuse($actor, $document, $this->reason($state), 409);
        }

        try {
            $contents = $this->store->read($document->tenant_id, $document->id, $document->encryption_key, $document->sha256);
        } catch (DocumentUnreadable $e) {
            // Deleted a moment ago. Then nothing is wrong with the server.
            $state = DB::table('document_states')->where('document_id', $document->id)->value('state');
            $state === 'clean' || $this->refuse($actor, $document, $this->reason($state), 409);
            Log::error($e->getMessage());
            $this->securityLog->failed('financial_document.unreadable', $this->entity($actor, $document));
            abort(500, 'The file cannot be read. Tell whoever runs the server.');
        }

        try {
            DB::transaction(fn () => $this->record($actor, $document, 'downloaded'));
        } catch (QueryException $e) {
            // PostgreSQL has the last word: a scan may have found something a moment ago, or somebody removed it.
            $state = $e->getCode() === self::CHECK_VIOLATION ? DB::table('document_states')->where('document_id', $document->id)->value('state') : 'clean';
            $state === 'clean' ? throw $e : $this->refuse($actor, $document, $this->reason($state), 409);
        }

        $this->securityLog->changed('financial_document.downloaded', $this->entity($actor, $document));

        return $contents;
    }

    /** Without the right to see names, one that says nothing. */
    public function fileName(User $actor, Document $document): string
    {
        return $this->rights($actor, $this->transactionOf($document))['sensitive'] ? $document->original_name : $this->plainName($document);
    }

    public function plainName(Document $document): string
    {
        return 'document-'.substr($document->id, 0, 8).'.'.['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$document->mime_type];
    }

    /** Ordinary ones can be opened without the permission for sensitive ones. Back to sensitive is always possible. */
    public function markSensitive(User $actor, Document $document, array $attributes): void
    {
        $transaction = $this->transactionOf($document);
        $this->ensureAllowed($this->rights($actor, $transaction)['sensitive']);
        $data = Validator::make($attributes, ['is_sensitive' => ['required', 'boolean']])->validate();
        $isSensitive = filter_var($data['is_sensitive'], FILTER_VALIDATE_BOOLEAN);

        if (! $isSensitive) {
            $this->ensure($document->uploaded_by_user_id !== $actor->id, 'is_sensitive', 'Someone other than the uploader decides that a document is ordinary.');
            $this->ensure($transaction->assistance_distribution_id === null, 'is_sensitive', 'Documents of assistance are always sensitive.');
        }

        // The same lock as in PostgreSQL. Two people who decide the same are both right.
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["document_events:{$document->id}"]);

        if ($this->isSensitive($document) !== $isSensitive) {
            $event = $isSensitive ? 'marked_sensitive' : 'marked_ordinary';
            $this->record($actor, $document, $event);
            $this->securityLog->changed("financial_document.{$event}", $this->entity($actor, $document));
        }
    }

    /** What people did with it, what they decided, what scans said and when the file was erased, latest first, for whoever may open it as far as its content goes. */
    public function history(User $actor, Document $document): LengthAwarePaginator
    {
        $this->ensureAllowed($this->mayOpen($actor, $document));
        $scans = DB::table('document_scans')->where('document_id', $document->id)
            ->selectRaw("scanned_at as at, 'scanned' as event, null::uuid as actor_user_id, result, finding, null as reason, id");
        $steps = DB::table('document_keeping_steps')->where('document_id', $document->id)->selectRaw('created_at as at, step as event, actor_user_id, null as result, ground as finding, reason, id');
        $erasure = DB::table('document_erasures')->where('document_id', $document->id)->selectRaw("created_at as at, 'erased' as event, null::uuid as actor_user_id, null as result, null as finding, null as reason, document_id as id");
        $decisions = DB::table('financial_document_decisions')->where('document_id', $document->id)
            ->selectRaw('created_at as at, decision as event, decided_by_user_id, null as result, null as finding, reason, id');

        return DB::query()->fromSub(DB::table('document_events')->where('document_id', $document->id)
            ->selectRaw('created_at as at, event, actor_user_id, null as result, null as finding, null as reason, id')->unionAll($scans)->unionAll($decisions)->unionAll($steps)->unionAll($erasure), 'history')
            ->select('at', 'event', 'actor_user_id', 'result', 'finding', 'reason')->orderByDesc('at')->orderBy('id')->paginate(50);
    }

    /** The latest that nobody can open, of those transactions whose documents this user may see. Infected ones also after they were removed or deleted. */
    public function blocked(User $actor): array
    {
        if (! $this->access->hasPermission($actor, TransactionService::VIEW) || ! $this->access->hasPermission($actor, self::VIEW)) {
            return [];
        }

        $accounts = $this->access->limitToBranches(FinancialAccount::query(), $actor)->openTo($actor, TransactionService::VIEW, $this->access);
        $transactions = FinancialTransaction::touching($accounts)->select('id')->toBase();

        return DB::table('document_states as s')
            ->join('financial_transaction_documents as l', fn ($join) => $join->on('l.document_id', 's.document_id')->on('l.tenant_id', 's.tenant_id'))
            ->where(fn ($query) => $query->whereIn('s.state', ['unscannable', 'failed'])->orWhereExists(fn ($scans) => $scans->from('document_scans as i')
                ->whereColumn('i.tenant_id', 's.tenant_id')->whereColumn('i.document_id', 's.document_id')->where('i.result', 'infected')))->whereIn('l.financial_transaction_id', $transactions)
            ->select('s.document_id as id', 'l.financial_transaction_id', 's.state')
            ->selectRaw("(select max(scanned_at) from document_scans a where a.tenant_id = s.tenant_id and a.document_id = s.document_id) as scanned_at,
                exists (select 1 from document_scans c where c.tenant_id = s.tenant_id and c.document_id = s.document_id and c.result = 'clean') as was_clean,
                exists (select 1 from document_scans i where i.tenant_id = s.tenant_id and i.document_id = s.document_id and i.result = 'infected') as is_infected")
            ->orderByDesc('scanned_at')->orderBy('id')->limit(50)->get()->all();
    }

    /** By permission, branch and account. The uploader and whoever recorded the transaction are still left out. */
    public function mayDecide(User $actor, Document $document, FinancialTransaction $transaction): bool
    {
        $rights = $this->rights($actor, $transaction);

        return $rights['accept'] && $rights[$this->isSensitive($document) ? 'sensitive' : 'ordinary'];
    }

    /** Request, confirm or decline its permanent deletion. */
    public function mayDelete(User $actor, Document $document): bool
    {
        $rights = $this->rights($actor, $this->transactionOf($document));

        return $rights['delete'] && $rights[$this->isSensitive($document) ? 'sensitive' : 'ordinary'];
    }

    /** That there are documents, and in which state. */
    public function maySee(User $actor, FinancialTransaction $transaction): bool
    {
        return $this->rights($actor, $transaction)['ordinary'];
    }

    /** By permission, branch and account. Says nothing about the scan. */
    private function mayOpen(User $actor, Document $document): bool
    {
        return $this->rights($actor, $this->transactionOf($document))[$this->isSensitive($document) ? 'sensitive' : 'ordinary'];
    }

    /**
     * Which of its documents this user may open, and whether they may decide on those, or have them deleted. One account of the transaction must allow it, with all permissions there.
     *
     * @return array{ordinary: bool, sensitive: bool, accept: bool, delete: bool}
     */
    private function rights(User $actor, FinancialTransaction $transaction): array
    {
        $allows = fn (string $permission) => fn (FinancialAccount $account) => Gate::forUser($actor)->allows($permission, $account);
        $accounts = $transaction->accounts()->get()->filter($allows(TransactionService::VIEW))->filter($allows(self::VIEW));

        return ['ordinary' => $accounts->isNotEmpty(), 'sensitive' => $accounts->contains($allows(self::VIEW_SENSITIVE)), 'accept' => $accounts->contains($allows(self::ACCEPT)),
            'delete' => $accounts->contains($allows(self::DELETE))];
    }

    private function isSensitive(Document $document): bool
    {
        return DB::table('document_sensitivity')->where('document_id', $document->id)->value('is_sensitive') !== false;
    }

    public function transactionOf(Document $document): FinancialTransaction
    {
        return FinancialTransaction::findOrFail(DB::table('financial_transaction_documents')->where('document_id', $document->id)->value('financial_transaction_id'));
    }

    private function refuse(User $actor, Document $document, string $message, int $status): never
    {
        $this->record($actor, $document, 'download_refused');
        $this->securityLog->changed('financial_document.download_refused', [...$this->entity($actor, $document), 'status' => $status]);

        throw new DownloadRefused($message, $status);
    }

    private function record(User $actor, Document $document, string $event): void
    {
        DB::table('document_events')->insert(['tenant_id' => $document->tenant_id, 'document_id' => $document->id, 'event' => $event, 'actor_user_id' => $actor->id]);
    }

    private function reason(string $state): string
    {
        return match ($state) {
            'waiting', 'failed' => 'The file has not been scanned for viruses yet. Try again later.',
            'removed' => 'The document was removed.',
            'deleted' => 'The file was deleted for good.',
            'infected' => 'The file is blocked, because the scanner found something in it.',
            default => 'The file cannot be scanned, so nobody can open it. Upload it again in another form.',
        };
    }

    private function described(FinancialTransaction $transaction): Builder
    {
        return Document::query()
            ->join('financial_transaction_documents as link', fn ($join) => $join->on('link.document_id', 'documents.id')->on('link.tenant_id', 'documents.tenant_id'))
            ->join('document_states as states', fn ($join) => $join->on('states.document_id', 'documents.id')->on('states.tenant_id', 'documents.tenant_id'))
            ->join('document_sensitivity as marks', fn ($join) => $join->on('marks.document_id', 'documents.id')->on('marks.tenant_id', 'documents.tenant_id'))
            ->join('document_evidence as evidence', fn ($join) => $join->on('evidence.document_id', 'documents.id')->on('evidence.tenant_id', 'documents.tenant_id'))
            ->join('document_keeping as keeping', fn ($join) => $join->on('keeping.document_id', 'documents.id')->on('keeping.tenant_id', 'documents.tenant_id'))
            ->where('link.financial_transaction_id', $transaction->id)
            ->select('documents.*', 'states.state', 'marks.is_sensitive', 'evidence.decision', 'evidence.reason', 'evidence.decided_by_user_id', 'evidence.decided_at', 'evidence.counts as is_evidence', 'keeping.is_on_hold', 'keeping.kept_until')
            ->selectRaw('keeping.request_id is not null as is_deletion_requested')
            ->selectRaw("exists (select 1 from documents o join financial_transaction_documents l on l.tenant_id = o.tenant_id and l.document_id = o.id
                join financial_transactions t on t.tenant_id = l.tenant_id and t.id = l.financial_transaction_id
                where o.tenant_id = documents.tenant_id and o.sha256 = documents.sha256 and t.id <> link.financial_transaction_id and t.status <> 'cancelled'
                    and (select x.state from document_states x where x.tenant_id = o.tenant_id and x.document_id = o.id) <> 'removed'
                    and not exists (select 1 from document_erasures x where x.tenant_id = o.tenant_id and x.document_id = o.id and x.kind = 'removal')) as is_same_file_used_elsewhere")
            // Evidence that came after the books of its day were closed.
            ->selectRaw('coalesce((select closed_through >= ? from financial_closings c where c.tenant_id = documents.tenant_id and c.created_at <= documents.created_at
                order by number desc limit 1), false) as is_added_after_closing', [$transaction->transaction_date->toDateString()])
            ->orderBy('documents.created_at')->orderBy('documents.id');
    }

    private function present(User $actor, array $rights, FinancialTransaction $transaction, Document $document): array
    {
        // Whoever may only upload learns no more than what became of the file.
        if (! $rights['ordinary']) {
            return [...array_intersect_key($document->toArray(), array_flip(['id', 'state', 'mime_type', 'size_bytes', 'created_at'])), 'can_download' => false, 'can_accept' => false];
        }

        $mayOpen = $rights[$document->is_sensitive ? 'sensitive' : 'ordinary'];
        $mayDecide = $mayOpen && $rights['accept'] && ! in_array($actor->id, [$document->uploaded_by_user_id, $transaction->recorded_by_user_id], true);

        return [
            ...array_diff_key($document->toArray(), ['reason' => 1, 'is_same_file_used_elsewhere' => 1]),
            ...($rights['sensitive'] && $document->state !== 'deleted' ? ['original_name' => $document->original_name] : []),
            // It says something about the content.
            ...($mayOpen ? ['reason' => $document->reason] : []),
            // A warning for whoever decides. Where else it was used is not said, because they may not see that.
            ...($mayDecide ? ['is_same_file_used_elsewhere' => $document->is_same_file_used_elsewhere] : []),
            'can_download' => $document->state === 'clean' && $mayOpen,
            'can_accept' => $mayDecide && $document->state === 'clean' && ! $document->is_evidence && $document->decision !== 'withdrawn' && $transaction->status !== TransactionStatus::Cancelled,
        ];
    }

    private function ensureAllowed(bool $isAllowed): void
    {
        if (! $isAllowed) {
            throw new AuthorizationException;
        }
    }

    private function entity(User $actor, Document $document): array
    {
        return ['actor_id' => $actor->id, 'entity_type' => 'financial_document', 'entity_id' => $document->id];
    }
}
