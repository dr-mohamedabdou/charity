<?php

namespace App\Domain\Documents\Services;

use App\Domain\Documents\Models\Document;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\SocialAssessment\Services\ChecksInput;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Whether a document is evidence for its transaction. A person decides that, never the upload or the scan. It does not
 * say that the document is genuine. PostgreSQL checks everything here as well.
 */
class DocumentDecisions
{
    use ChecksInput;

    private const CHANGED = 'The transaction was changed since. Reload, and look at it again.';

    public function __construct(private readonly DocumentAccess $access, private readonly SecurityLog $securityLog) {}

    /** For the version of the transaction that the person has seen. */
    public function accept(User $actor, Document $document, array $attributes): void
    {
        $version = (int) Validator::make($attributes, ['version' => ['required', 'integer']])->validate()['version'];

        $this->decide($actor, $document, 'accepted', function (FinancialTransaction $transaction, object $present) use ($document, $version) {
            $this->ensure($transaction->version === $version, 'version', self::CHANGED);
            $this->ensure(DB::table('document_states')->where('document_id', $document->id)->value('state') === 'clean', 'document', 'Only a document in which the scanner found nothing can be accepted.');
            $this->ensure(! $present->counts, 'document', 'The document is accepted already.');
        });
    }

    /** Also takes back an acceptance, as long as the transaction is a draft. */
    public function reject(User $actor, Document $document, array $attributes): void
    {
        $this->decide($actor, $document, 'rejected', function (FinancialTransaction $transaction, object $present) {
            $this->ensure($present->decision !== 'rejected', 'document', 'The document is rejected already.');
            $this->ensure($present->decision !== 'accepted' || $transaction->status === TransactionStatus::Draft, 'document', 'The transaction is posted. Withdraw the document instead.');
        }, $this->reason($attributes));
    }

    /** For evidence that turns out to be wrong after posting. The transaction stays as it is, and counts as missing evidence again. */
    public function withdraw(User $actor, Document $document, array $attributes): void
    {
        $this->decide($actor, $document, 'withdrawn', fn (FinancialTransaction $transaction, object $present) => $this->ensure(
            $present->decision === 'accepted' && $transaction->status === TransactionStatus::Posted, 'document', 'Only accepted evidence of a posted transaction is withdrawn. Reject it instead.',
        ), $this->reason($attributes));
    }

    /** @param  callable(FinancialTransaction, object): mixed  $check  Receives the present decision as well. */
    private function decide(User $actor, Document $document, string $decision, callable $check, ?string $reason = null): void
    {
        $transaction = $this->access->transactionOf($document);

        if (! $this->access->mayDecide($actor, $document, $transaction)) {
            throw new AuthorizationException;
        }

        if (in_array($actor->id, [$document->uploaded_by_user_id, $transaction->recorded_by_user_id], true)) {
            throw new AuthorizationException('Someone decides who neither uploaded the document nor recorded the transaction.');
        }

        DB::transaction(function () use ($actor, $document, $transaction, $decision, $check, $reason) {
            // The same locks as in PostgreSQL. Null once it is posted or cancelled, and then it stays so.
            $transaction = FinancialTransaction::whereKey($transaction->id)->lockForUpdate()->first() ?? $transaction->refresh();
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["financial_document_decisions:{$document->id}"]);
            $present = DB::table('document_evidence')->where('document_id', $document->id)->first();
            $this->ensure($transaction->status !== TransactionStatus::Cancelled, 'status', 'The transaction was cancelled.');
            $this->ensure($present->decision !== 'withdrawn', 'document', 'A withdrawn document does not count again. Upload it once more if that was a mistake.');
            $check($transaction, $present);

            DB::table('financial_document_decisions')->insert([
                'tenant_id' => $document->tenant_id, 'document_id' => $document->id, 'decision' => $decision, 'transaction_version' => $transaction->version,
                'reason' => $reason, 'decided_by_user_id' => $actor->id,
            ]);
        });
        $this->securityLog->changed("financial_document.{$decision}", ['actor_id' => $actor->id, 'entity_type' => 'financial_document', 'entity_id' => $document->id]);
    }

    private function reason(array $attributes): string
    {
        return Validator::make($attributes, ['reason' => ['required', 'string', 'max:2000']])->validate()['reason'];
    }
}
