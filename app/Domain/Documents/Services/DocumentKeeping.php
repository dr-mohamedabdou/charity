<?php

namespace App\Domain\Documents\Services;

use App\Domain\Documents\DocumentStore;
use App\Domain\Documents\Models\Document;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\SocialAssessment\Services\ChecksInput;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * How long documents stay, and who may have them deleted. This only records decisions, which count at once; DocumentEraser
 * deletes the bytes within about a minute. PostgreSQL checks every step again.
 */
class DocumentKeeping
{
    use ChecksInput;

    private const REASON = ['required', 'string', 'max:2000'];

    public function __construct(
        private readonly DocumentAccess $documents,
        private readonly DocumentStore $store,
        private readonly DocumentService $uploads,
        private readonly AccessControl $access,
        private readonly TenantContext $context,
        private readonly SecurityLog $securityLog,
    ) {}

    /** A wrong file, while the transaction is a draft. It can be brought back for 30 days. */
    public function remove(User $actor, Document $document): void
    {
        $this->uploads->authorize($actor, $this->documents->transactionOf($document));

        if ($document->uploaded_by_user_id !== $actor->id) {
            throw new AuthorizationException('Only the uploader removes a document.');
        }

        $this->step($actor, $document, 'removed', function (FinancialTransaction $transaction, object $present) {
            $this->ensure($transaction->status === TransactionStatus::Draft, 'status', 'Documents are removed only while the transaction is a draft. Withdraw it instead.');
            $this->ensure($present->state !== 'removed', 'document', 'The document is removed already.');
            $this->ensureNotOnHold($present);
        });
    }

    public function restore(User $actor, Document $document): void
    {
        $this->uploads->authorize($actor, $this->documents->transactionOf($document));
        $this->step($actor, $document, 'restored', function (FinancialTransaction $transaction, object $present) use ($document) {
            $this->ensure($transaction->status !== TransactionStatus::Cancelled, 'status', 'The transaction was cancelled.');
            $removedAt = DB::table('document_keeping_steps')->where('document_id', $document->id)->where('step', 'removed')->max('created_at');
            $this->ensure($present->state === 'removed' && ($present->is_on_hold || now()->subDays(30)->lt($removedAt)), 'document', 'Only a removed document can be brought back, and only within 30 days or while it is on hold.');
            $this->ensure($this->store->exists($document->tenant_id, $document->id), 'document', 'The file is gone already.');
            $this->uploads->ensureRoomFor($transaction);
        });
    }

    /** For good, also evidence of something posted. Nothing happens until someone else confirms it. */
    public function requestDeletion(User $actor, Document $document, array $attributes): void
    {
        $this->authorizeDeletion($actor, $document);
        $data = Validator::make($attributes, ['ground' => ['required', 'string', Rule::in(['must_not_be_here', 'period_over'])], 'reason' => self::REASON])->validate();
        $this->step($actor, $document, 'deletion_requested', function (FinancialTransaction $transaction, object $present) use ($data) {
            $this->ensure($present->request_id === null, 'document', 'Its deletion is requested already.');
            $this->ensureNotOnHold($present);
            $this->ensureNoLongerNeeded($data['ground'], $present);
        }, $data);
    }

    public function confirmDeletion(User $actor, Document $document, array $attributes): void
    {
        $this->authorizeDeletion($actor, $document);
        $request = Validator::make($attributes, ['request_id' => ['required', 'uuid']])->validate();
        $this->step($actor, $document, 'deletion_confirmed', function (FinancialTransaction $transaction, object $present) use ($actor, $document, $request) {
            $this->ensureOpen($present, $request['request_id']);
            $this->ensure($present->requested_by_user_id !== $actor->id, 'request_id', 'Someone else must confirm the deletion.');
            $this->ensureNotOnHold($present);
            $this->ensureNoLongerNeeded($present->ground, $present);
            // Someone who left, or lost the account since.
            $this->ensure($this->documents->mayDelete(User::findOrFail($present->requested_by_user_id), $document), 'request_id', 'Whoever asked for the deletion may no longer do so. Decline the request, and ask again.');
        }, $request);
    }

    /** By a second person, or by whoever asked for it. */
    public function declineDeletion(User $actor, Document $document, array $attributes): void
    {
        $this->authorizeDeletion($actor, $document);
        $data = Validator::make($attributes, ['request_id' => ['required', 'uuid'], 'reason' => self::REASON])->validate();
        $this->step($actor, $document, 'deletion_declined', fn (FinancialTransaction $transaction, object $present) => $this->ensureOpen($present, $data['request_id']), $data);
    }

    /** Requests that wait for a second person, oldest first. */
    public function deletionRequests(User $actor): LengthAwarePaginator
    {
        return $this->deletable($actor)->whereNotNull('k.request_id')
            ->addSelect('k.request_id', 'k.ground', 'k.reason', 'k.requested_by_user_id', 'k.requested_at')->orderBy('k.requested_at')->orderBy('k.document_id')->paginate(50);
    }

    /** Documents that need not be kept any longer. Nothing deletes them until people decide it. */
    public function pastPeriod(User $actor): LengthAwarePaginator
    {
        return $this->deletable($actor)->whereRaw('k.kept_until < current_date')->addSelect('k.request_id')->orderBy('k.kept_until')->orderBy('k.document_id')->paginate(50);
    }

    /** For a dispute or an audit: nothing of this transaction is removed or deleted until it is released. */
    public function hold(User $actor, FinancialTransaction $transaction, array $attributes): array
    {
        $this->authorizeHold($actor, $transaction);
        $data = Validator::make($attributes, ['is_on_hold' => ['required', 'boolean'], 'reason' => self::REASON])->validate();
        $isPlaced = filter_var($data['is_on_hold'], FILTER_VALIDATE_BOOLEAN);

        DB::transaction(function () use ($actor, $transaction, $data, $isPlaced) {
            // In the same order as the steps, or both could wait for each other.
            FinancialTransaction::whereKey($transaction->id)->lockForUpdate()->first();
            $this->lock($transaction);
            $this->ensure($this->isOnHold($transaction) !== $isPlaced, 'is_on_hold', $isPlaced ? 'It is on hold already.' : 'It is not on hold.');
            DB::table('financial_document_holds')->insert([
                'tenant_id' => $transaction->tenant_id, 'financial_transaction_id' => $transaction->id, 'step' => $isPlaced ? 'placed' : 'released', 'reason' => $data['reason'], 'actor_user_id' => $actor->id,
            ]);
        });
        $this->securityLog->changed('financial_document_hold.'.($isPlaced ? 'placed' : 'released'), ['actor_id' => $actor->id, 'entity_type' => 'financial_transaction', 'entity_id' => $transaction->id]);

        return $this->holds($actor, $transaction);
    }

    /** Everything that was decided about it, latest first. */
    public function holds(User $actor, FinancialTransaction $transaction): array
    {
        $this->authorizeHold($actor, $transaction);

        return ['is_on_hold' => $this->isOnHold($transaction), 'history' => DB::table('financial_document_holds')->where('financial_transaction_id', $transaction->id)
            ->select('step', 'reason', 'actor_user_id', 'created_at')->orderByDesc('created_at')->get()->all()];
    }

    /** All there ever were, latest first. The first one counts; without any, documents of posted transactions are kept for good. */
    public function periods(User $actor): array
    {
        $this->authorizeRules($actor);

        return DB::table('financial_document_periods')->select('number', 'years', 'created_by_user_id', 'created_at')->orderByDesc('number')->get()->all();
    }

    public function setPeriod(User $actor, array $attributes): array
    {
        $this->authorizeRules($actor);
        $years = (int) Validator::make($attributes, ['years' => ['required', 'integer', 'between:5,100']])->validate()['years'];

        DB::transaction(function () use ($actor, $years) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["financial_document_periods:{$this->context->id()}"]);
            $this->ensure(DB::table('financial_document_periods')->orderByDesc('number')->value('years') !== $years, 'years', 'This is the period already.');
            DB::table('financial_document_periods')->insert(['tenant_id' => $this->context->id(), 'years' => $years, 'created_by_user_id' => $actor->id]);
        });
        $this->securityLog->changed('financial_document_period.set', ['actor_id' => $actor->id, 'entity_type' => 'tenant', 'entity_id' => $this->context->id()]);

        return $this->periods($actor);
    }

    private function step(User $actor, Document $document, string $step, callable $check, array $values = []): void
    {
        DB::transaction(function () use ($actor, $document, $step, $check, $values) {
            $transaction = $this->documents->transactionOf($document);
            // The same locks as in PostgreSQL. Null once it is posted or cancelled, and then it stays so.
            $transaction = FinancialTransaction::whereKey($transaction->id)->lockForUpdate()->first() ?? $transaction->refresh();
            $this->lock($transaction);
            $present = DB::table('document_keeping as k')->join('document_states as s', fn ($join) => $join->on('s.tenant_id', 'k.tenant_id')->on('s.document_id', 'k.document_id'))
                ->where('k.document_id', $document->id)->selectRaw('k.*, s.state, k.kept_until < current_date as is_period_over')->first();
            $this->ensure($present->state !== 'deleted', 'document', 'The document was deleted.');
            $check($transaction, $present);
            DB::table('document_keeping_steps')->insert(['tenant_id' => $document->tenant_id, 'document_id' => $document->id, 'step' => $step, 'actor_user_id' => $actor->id, ...$values]);
        });
        $this->securityLog->changed("financial_document.{$step}", ['actor_id' => $actor->id, 'entity_type' => 'financial_document', 'entity_id' => $document->id]);
    }

    private function lock(FinancialTransaction $transaction): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["document_keeping:{$transaction->id}"]);
    }

    private function isOnHold(FinancialTransaction $transaction): bool
    {
        return DB::table('financial_document_hold_states')->where('financial_transaction_id', $transaction->id)->exists();
    }

    private function ensureNotOnHold(object $present): void
    {
        $this->ensure(! $present->is_on_hold, 'document', 'The documents of this transaction are on hold.');
    }

    private function ensureOpen(object $present, string $request): void
    {
        $this->ensure($present->request_id === strtolower($request), 'request_id', 'This request is no longer open. Reload, and look at it again.');
    }

    private function ensureNoLongerNeeded(string $ground, object $present): void
    {
        $this->ensure($ground !== 'period_over' || $present->is_period_over === true, 'ground', 'The document must be kept longer.');
    }

    /** Of one's accounts, for people who may have documents deleted. */
    private function deletable(User $actor): Builder
    {
        foreach ([TransactionService::VIEW, DocumentAccess::VIEW, DocumentAccess::DELETE] as $permission) {
            $this->allow($this->access->hasPermission($actor, $permission));
        }

        $accounts = $this->access->limitToBranches(FinancialAccount::query(), $actor)->openTo($actor, TransactionService::VIEW, $this->access);

        return DB::table('document_keeping as k')->join('document_states as s', fn ($join) => $join->on('s.tenant_id', 'k.tenant_id')->on('s.document_id', 'k.document_id'))
            ->where('s.state', '<>', 'deleted')->whereIn('k.financial_transaction_id', FinancialTransaction::touching($accounts)->select('id')->toBase())
            // The reason may say what the file shows.
            ->when(! $this->access->hasPermission($actor, DocumentAccess::VIEW_SENSITIVE), fn (Builder $query) => $query->whereRaw(
                'not (select m.is_sensitive from document_sensitivity m where m.tenant_id = k.tenant_id and m.document_id = k.document_id)'))
            ->select('k.document_id as id', 'k.financial_transaction_id', 's.state', 'k.kept_until', 'k.is_on_hold');
    }

    private function authorizeDeletion(User $actor, Document $document): void
    {
        $this->allow($this->documents->mayDelete($actor, $document));
    }

    private function authorizeHold(User $actor, FinancialTransaction $transaction): void
    {
        $this->authorizeRules($actor);
        $this->allow($this->documents->maySee($actor, $transaction));
    }

    /** For every branch. */
    private function authorizeRules(User $actor): void
    {
        $this->allow($this->access->hasPermission($actor, EvidenceRequirements::MANAGE_RULES) && $this->access->hasOrganizationWideAccess($actor));
    }

    private function allow(bool $isAllowed): void
    {
        if (! $isAllowed) {
            throw new AuthorizationException;
        }
    }
}
