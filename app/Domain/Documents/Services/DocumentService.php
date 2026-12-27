<?php

namespace App\Domain\Documents\Services;

use App\Domain\Documents\DocumentStore;
use App\Domain\Documents\FileInspector;
use App\Domain\Documents\FileRefused;
use App\Domain\Documents\Models\Document;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\SocialAssessment\Services\ChecksInput;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/** Uploading. A new file waits until the scanner has seen it; this never decides that a file is harmless. */
class DocumentService
{
    use ChecksInput;

    public const UPLOAD = 'financial_documents.upload';

    /** Those that nobody can ever open are not counted here. */
    private const MAX_PER_TRANSACTION = 10;

    private const MAX_WITH_USELESS = 30;

    /** So that no organization fills the disk or the scanner's queue. */
    private const MAX_PER_HOUR = 600;

    private const ALREADY_SAVED = 'This document has already been saved.';

    public function __construct(
        private readonly DocumentStore $store,
        private readonly FileInspector $inspector,
        private readonly SecurityLog $securityLog,
    ) {}

    /** Also for a posted transaction, of which it changes nothing. */
    public function upload(User $actor, FinancialTransaction $transaction, array $attributes): Document
    {
        $this->authorize($actor, $transaction);
        $limit = "documents-saved|{$transaction->tenant_id}";

        if (RateLimiter::tooManyAttempts($limit, self::MAX_PER_HOUR)) {
            throw new ThrottleRequestsException('Your organization has saved too many documents within an hour. Try again later.', headers: ['Retry-After' => RateLimiter::availableIn($limit)]);
        }

        $data = Validator::make($attributes, ['file' => ['required', 'file'], 'client_reference' => ['required', 'uuid']])->validate();
        /** @var UploadedFile $file */
        $file = $data['file'];
        $name = $this->name($file);
        $this->ensure($file->getSize() <= FileInspector::MAX_BYTES, 'file', 'The file must have between 1 byte and 10 MB.');
        $contents = $file->getContent();

        try {
            $type = $this->inspector->inspect($contents, $name);
        } catch (FileRefused $e) {
            $this->ensure(false, 'file', $e->getMessage());
        }

        $document = $this->transaction(function () use ($actor, $transaction, $data, $name, $contents, $type) {
            $this->ensureAcceptsDocuments($transaction);
            $this->ensure(Document::where('client_reference', $data['client_reference'])->doesntExist(), 'client_reference', self::ALREADY_SAVED);
            $this->ensure($this->store->hasRoom(strlen($contents)), 'file', 'There is no room for more documents at the moment. Tell whoever runs the server.');

            return $this->save($actor, $transaction, $data['client_reference'], $name, $contents, $type);
        }, 'client_reference', self::ALREADY_SAVED);
        // Only what was saved counts. Otherwise someone without permission could use it up.
        RateLimiter::hit($limit, 3600);

        return $document;
    }

    private function save(User $actor, FinancialTransaction $transaction, string $reference, string $name, string $contents, string $type): Document
    {
        $id = (string) Str::uuid();
        // The file first. If anything fails from here on, only a file that nobody can reach is left, and not a record without its file.
        $stored = $this->store->write($transaction->tenant_id, $id, $contents);

        try {
            $document = new Document;
            $document->forceFill([
                ...$stored, 'id' => $id, 'original_name' => $name, 'mime_type' => $type, 'client_reference' => $reference, 'uploaded_by_user_id' => $actor->id,
            ])->save();
            DB::table('financial_transaction_documents')->insert(['tenant_id' => $transaction->tenant_id, 'document_id' => $id, 'financial_transaction_id' => $transaction->id]);
            DB::table('document_events')->insert(['tenant_id' => $transaction->tenant_id, 'document_id' => $id, 'event' => 'uploaded', 'actor_user_id' => $actor->id]);
        } catch (Throwable $e) {
            $this->store->delete($transaction->tenant_id, $id);

            throw $e;
        }

        $this->securityLog->changed('financial_document.uploaded', ['actor_id' => $actor->id, 'entity_type' => 'financial_document', 'entity_id' => $id, 'transaction_id' => $transaction->id]);

        return $document->refresh();
    }

    /** Whoever can see the transaction through one of its accounts, and may upload there. */
    public function authorize(User $actor, FinancialTransaction $transaction): void
    {
        $isAllowed = $transaction->accounts()->get()->contains(fn (FinancialAccount $account) => Gate::forUser($actor)->allows(TransactionService::VIEW, $account)
            && Gate::forUser($actor)->allows(self::UPLOAD, $account));

        if (! $isAllowed) {
            throw new AuthorizationException;
        }
    }

    private function ensureAcceptsDocuments(FinancialTransaction $transaction): void
    {
        // Keeps a draft from being cancelled meanwhile. Null once it is posted or cancelled, and then it stays so.
        $status = (FinancialTransaction::whereKey($transaction->id)->lockForUpdate()->first() ?? FinancialTransaction::findOrFail($transaction->id))->status;
        $this->ensure($status !== TransactionStatus::Cancelled, 'status', 'The transaction was cancelled.');
        $states = $this->ensureRoomFor($transaction);
        $this->ensure($states->count() < self::MAX_WITH_USELESS, 'file', 'Too many files of this transaction could not be used. It takes no more.');
    }

    /** @return Collection<int, string> The states of all its documents. */
    public function ensureRoomFor(FinancialTransaction $transaction): Collection
    {
        // The same lock as in PostgreSQL, which has the last word.
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["financial_documents:{$transaction->id}"]);
        $states = DB::table('document_states as s')->join('financial_transaction_documents as l', fn ($join) => $join->on('l.document_id', 's.document_id')->on('l.tenant_id', 's.tenant_id'))
            ->where('l.financial_transaction_id', $transaction->id)->pluck('s.state');
        $this->ensure($states->diff(['infected', 'unscannable', 'removed', 'deleted'])->count() < self::MAX_PER_TRANSACTION, 'file', 'A transaction has at most ten documents.');

        return $states;
    }

    /** Only for people to recognize the file. It is never part of a path. */
    private function name(UploadedFile $file): string
    {
        $name = $file->getClientOriginalName();
        $this->ensure(mb_check_encoding($name, 'UTF-8'), 'file', 'The name of the file cannot be read. Rename it.');
        // Marks that turn the direction of writing could make "gpj.exe" look like "exe.jpg".
        $name = trim(preg_replace('/[\p{Cc}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name));
        $this->ensure($name !== '' && mb_strlen($name) <= 255, 'file', 'The name of the file must have at most 255 characters.');

        return $name;
    }
}
