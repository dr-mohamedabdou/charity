<?php

namespace App\Domain\Documents\Services;

use App\Domain\Documents\DocumentStore;
use App\Domain\Documents\DocumentUnreadable;
use App\Domain\Documents\DownloadRefused;
use App\Domain\Documents\Models\Document;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Identity\Models\User;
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

    private const CHECK_VIOLATION = '23514';

    public function __construct(private readonly DocumentStore $store, private readonly SecurityLog $securityLog) {}

    /** All documents of a transaction, also those that this user cannot open. */
    public function list(User $actor, FinancialTransaction $transaction): array
    {
        $this->ensureAllowed($this->reaches($actor, $transaction));

        return $this->described($transaction)->get()->map(fn (Document $document) => $this->present($actor, $document))->all();
    }

    public function describe(User $actor, Document $document): array
    {
        return $this->present($actor, $this->described($this->transactionOf($document))->findOrFail($document->id));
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
            Log::error($e->getMessage());
            $this->securityLog->failed('financial_document.unreadable', $this->entity($actor, $document));
            abort(500, 'The file cannot be read. Tell whoever runs the server.');
        }

        try {
            DB::transaction(fn () => $this->record($actor, $document, 'downloaded'));
        } catch (QueryException $e) {
            // PostgreSQL has the last word: a scan may have found something a moment ago.
            $e->getCode() === self::CHECK_VIOLATION ? $this->refuse($actor, $document, $this->reason('infected'), 409) : throw $e;
        }

        $this->securityLog->changed('financial_document.downloaded', $this->entity($actor, $document));

        return $contents;
    }

    /** Without the right to see names, one that says nothing. */
    public function fileName(User $actor, Document $document): string
    {
        return $this->seesNames($actor, $document) ? $document->original_name : $this->plainName($document);
    }

    public function plainName(Document $document): string
    {
        return 'document-'.substr($document->id, 0, 8).'.'.['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$document->mime_type];
    }

    /** Ordinary ones can be opened without the permission for sensitive ones. Back to sensitive is always possible. */
    public function markSensitive(User $actor, Document $document, array $attributes): void
    {
        $transaction = $this->transactionOf($document);
        $this->ensureAllowed($this->reaches($actor, $transaction, self::VIEW_SENSITIVE));
        $data = Validator::make($attributes, ['is_sensitive' => ['required', 'boolean']])->validate();
        $isSensitive = filter_var($data['is_sensitive'], FILTER_VALIDATE_BOOLEAN);

        if (! $isSensitive) {
            $this->ensure($document->uploaded_by_user_id !== $actor->id, 'is_sensitive', 'Someone other than the uploader decides that a document is ordinary.');
            $this->ensure($transaction->assistance_distribution_id === null, 'is_sensitive', 'Documents of assistance are always sensitive.');
        }

        // The same lock as in PostgreSQL. Two people who decide the same are both right.
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["document_sensitivity:{$document->id}"]);

        if ($this->isSensitive($document) !== $isSensitive) {
            $event = $isSensitive ? 'marked_sensitive' : 'marked_ordinary';
            $this->record($actor, $document, $event);
            $this->securityLog->changed("financial_document.{$event}", $this->entity($actor, $document));
        }
    }

    /** What people did with it and what scans said, latest first, for whoever may open it as far as its content goes. */
    public function history(User $actor, Document $document): LengthAwarePaginator
    {
        $this->ensureAllowed($this->mayOpen($actor, $document));
        $scans = DB::table('document_scans')->where('document_id', $document->id)
            ->selectRaw("scanned_at as at, 'scanned' as event, null::uuid as actor_user_id, result, finding, id");

        return DB::query()->fromSub(DB::table('document_events')->where('document_id', $document->id)
            ->selectRaw('created_at as at, event, actor_user_id, null as result, null as finding, id')->unionAll($scans), 'history')
            ->select('at', 'event', 'actor_user_id', 'result', 'finding')->orderByDesc('at')->orderBy('id')->paginate(50);
    }

    /** By permission, branch and account. Says nothing about the scan. */
    private function mayOpen(User $actor, Document $document): bool
    {
        return $this->reaches($actor, $this->transactionOf($document), ...($this->isSensitive($document) ? [self::VIEW_SENSITIVE] : []));
    }

    /** Whether one account of the transaction opens it to this user, with all permissions there. */
    private function reaches(User $actor, FinancialTransaction $transaction, string ...$more): bool
    {
        return $transaction->accounts()->get()->contains(fn (FinancialAccount $account) => collect([TransactionService::VIEW, self::VIEW, ...$more])
            ->every(fn (string $permission) => Gate::forUser($actor)->allows($permission, $account)));
    }

    private function seesNames(User $actor, Document $document): bool
    {
        return $this->reaches($actor, $this->transactionOf($document), self::VIEW_SENSITIVE);
    }

    private function isSensitive(Document $document): bool
    {
        return DB::table('document_sensitivity')->where('document_id', $document->id)->value('is_sensitive') !== false;
    }

    private function transactionOf(Document $document): FinancialTransaction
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
            ->where('link.financial_transaction_id', $transaction->id)
            ->select('documents.*', 'states.state', 'marks.is_sensitive')
            // Evidence that came after the books of its day were closed.
            ->selectRaw('coalesce((select closed_through >= ? from financial_closings c where c.tenant_id = documents.tenant_id and c.created_at <= documents.created_at
                order by number desc limit 1), false) as is_added_after_closing', [$transaction->transaction_date->toDateString()])
            ->orderBy('documents.created_at')->orderBy('documents.id');
    }

    private function present(User $actor, Document $document): array
    {
        $seesNames = $this->seesNames($actor, $document);

        return [
            ...$document->toArray(),
            ...($seesNames ? ['original_name' => $document->original_name] : []),
            'can_download' => $document->state === 'clean' && $this->mayOpen($actor, $document),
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
