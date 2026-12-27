<?php

namespace App\Domain\Finance\Services;

use App\Domain\Assistance\Quantity;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialCategory;
use App\Domain\Finance\Models\FinancialClosing;
use App\Domain\Finance\Models\FinancialSetup;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Finance\ReversalKind;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Finance\TransactionType;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Branch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Drafts and posting. PostgreSQL checks posting as well, whoever does it; the checks here give
 * people a reason they can act on.
 */
class TransactionService extends FinanceService
{
    public const VIEW = 'financial_transactions.view';

    public const VIEW_SENSITIVE = 'financial_transactions.view_sensitive';

    public const POST = 'financial_transactions.post';

    private const RESERVED = 'Only deliveries of assistance use this category. Choose another one.';

    private const CHANGED = 'The transaction was changed by someone else. Reload and try again.';

    /** What an account held when its records here begin. Someone else posts it. */
    public function recordOpeningBalance(User $actor, FinancialAccount $account, array $attributes): FinancialTransaction
    {
        return $this->store($actor, TransactionType::OpeningBalance, $attributes, $account);
    }

    /** Income or an expense, by the type given. */
    public function record(User $actor, array $attributes): FinancialTransaction
    {
        $type = Validator::make($attributes, ['type' => ['required', Rule::in([TransactionType::Income->value, TransactionType::Expense->value])]])->validate()['type'];

        return $this->store($actor, TransactionType::from($type), $attributes);
    }

    /** One row holds both sides, so neither account can change without the other. */
    public function recordTransfer(User $actor, array $attributes): FinancialTransaction
    {
        return $this->store($actor, TransactionType::Transfer, $attributes);
    }

    /** Only by whoever recorded it, so that the person who posts it is always someone else. */
    public function update(User $actor, FinancialTransaction $transaction, array $attributes): FinancialTransaction
    {
        return $this->transaction(function () use ($actor, $transaction, $attributes) {
            $transaction = $this->lockDraft($transaction);
            $current = $transaction->accounts()->get()->each(fn (FinancialAccount $account) => Gate::forUser($actor)->authorize($transaction->recordingPermission(), $account));

            if ($transaction->recorded_by_user_id !== $actor->id) {
                throw new AuthorizationException('Only the person who recorded this can edit it. Cancel it instead.');
            }

            $this->ensure($transaction->reverses_transaction_id === null, 'status', 'A reversal cannot be edited. Cancel it and record another.');
            $opening = $transaction->type === TransactionType::OpeningBalance ? $current->first() : null;
            $transaction->forceFill($this->fields($actor, $transaction->type, $attributes, $opening, $transaction->category_id));

            if ($transaction->isDirty()) {
                $fields = array_keys($transaction->getDirty());
                $transaction->forceFill(['version' => $transaction->version + 1])->save();
                $this->log('financial_transaction.updated', $actor, $transaction->id, ['fields' => $fields]);
            }

            return $transaction->refresh();
        }, 'status', self::CHANGED);
    }

    /**
     * Makes a draft count. The version is named, so that nobody posts something they have not seen.
     *
     * A corrected opening balance names the reversal of the wrong one, and both are posted together.
     * One after the other would be refused if some of the money was already spent.
     */
    public function post(User $actor, FinancialTransaction $transaction, array $attributes): FinancialTransaction
    {
        try {
            return $this->transaction(function () use ($actor, $transaction, $attributes) {
                $data = Validator::make($attributes, ['version' => ['required', 'integer'], 'with_reversal_id' => ['nullable', 'uuid']])->validate();
                $transaction = $this->lockDraft($transaction);
                $accounts = $this->lockAccounts($actor, self::POST, $transaction->accountIds());
                $this->ensure((int) $data['version'] === $transaction->version, 'version', self::CHANGED);
                $reversal = isset($data['with_reversal_id']) ? $this->lockReversedOpening($transaction, $data['with_reversal_id']) : null;
                $drafts = array_values(array_filter([$reversal, $transaction]));

                foreach ($drafts as $draft) {
                    if ($draft->needsTwoPeople() && $draft->recorded_by_user_id === $actor->id) {
                        throw new AuthorizationException('Someone else must post what you recorded.');
                    }
                }

                $this->ensureBooksAreOpen($drafts);
                $accounts->each(fn (FinancialAccount $account) => $this->ensureCanTake($account, $transaction, $reversal));
                $this->ensureHasEvidence($transaction);

                if ($reversal !== null) {
                    DB::statement('set constraints financial_transactions_posting deferred');
                }

                foreach ($drafts as $draft) {
                    $this->markPosted($actor, $draft);
                }

                // Checks both now, not when the request ends.
                if ($reversal !== null) {
                    DB::statement('set constraints financial_transactions_posting immediate');
                }

                return $transaction->refresh();
            }, 'status', self::CHANGED);
        } catch (QueryException $e) {
            // PostgreSQL has the last word: a scan may have found something in the evidence a moment ago.
            if ($e->getCode() === '23514') {
                $this->ensureHasEvidence($transaction);
            }

            throw $e;
        }
    }

    /** By whoever recorded it, or someone who could post it. It stays visible. */
    public function cancel(User $actor, FinancialTransaction $transaction): FinancialTransaction
    {
        return $this->transaction(function () use ($actor, $transaction) {
            $transaction = $this->lockDraft($transaction);
            $permission = $transaction->recorded_by_user_id === $actor->id ? $transaction->recordingPermission() : self::POST;
            $transaction->accounts()->get()->each(fn (FinancialAccount $account) => Gate::forUser($actor)->authorize($permission, $account));

            $transaction->forceFill(['status' => TransactionStatus::Cancelled, 'cancelled_by_user_id' => $actor->id, 'cancelled_at' => now()])->save();
            $this->log('financial_transaction.cancelled', $actor, $transaction->id);

            return $transaction->refresh();
        }, 'status', self::CHANGED);
    }

    private function store(User $actor, TransactionType $type, array $attributes, ?FinancialAccount $account = null): FinancialTransaction
    {
        Gate::forUser($actor)->authorize($type->recordingPermission());

        return $this->transaction(function () use ($actor, $type, $attributes, $account) {
            $fields = $this->fields($actor, $type, $attributes, $account);
            $transaction = new FinancialTransaction;
            $transaction->forceFill([
                ...$fields, 'client_reference' => $this->clientReference($attributes), 'type' => $type,
                'currency' => $this->context->current()->currency_code, 'recorded_by_user_id' => $actor->id,
            ])->save();
            $this->log('financial_transaction.recorded', $actor, $transaction->id);

            return $transaction->refresh();
        }, 'client_reference', self::ALREADY_SAVED);
    }

    /** Checks the input, and locks the accounts that it names after checking that the actor may use them. */
    private function fields(User $actor, TransactionType $type, array $attributes, ?FinancialAccount $account, ?string $presentCategory = null): array
    {
        $names = match ($type) {
            TransactionType::OpeningBalance => [],
            TransactionType::Transfer => ['source_account_id', 'destination_account_id'],
            default => ['account_id'],
        };
        $ids = $account !== null ? [$account->id] : array_values(Validator::make($attributes, array_fill_keys($names, ['required', 'uuid']))->validate());
        $ids = array_map(strtolower(...), $ids);
        $this->ensure(count(array_unique($ids)) === count($ids), 'destination_account_id', 'Choose two different accounts.');
        $accounts = $this->lockAccounts($actor, $type->recordingPermission(), $ids);
        $accounts->each(fn (FinancialAccount $account) => $this->ensure($account->is_active, 'account', 'This account is not active.'));

        $data = Validator::make($attributes, [
            'amount' => ['required', ...Quantity::rules()],
            'transaction_date' => ['required', ...$this->dateRules()],
            'description' => ['nullable', 'string', 'max:500'],
            'reference' => ['nullable', 'string', 'max:100'],
            ...match ($type) {
                TransactionType::OpeningBalance => ['is_overdrawn' => $accounts[0]->allows_overdraft ? ['sometimes', 'required', 'boolean'] : ['sometimes', 'required', 'declined']],
                TransactionType::Transfer => [],
                default => $this->categorizedRules($accounts[0]),
            },
        ])->validate();
        $common = array_intersect_key($data, array_flip(['amount', 'transaction_date', 'description', 'reference']));

        if ($type === TransactionType::Transfer) {
            return [...$common, 'source_account_id' => $ids[0], 'destination_account_id' => $ids[1]];
        }

        $leaves = $type === TransactionType::Expense || filter_var($data['is_overdrawn'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $common += ['source_account_id' => $leaves ? $ids[0] : null, 'destination_account_id' => $leaves ? null : $ids[0]];

        if ($type === TransactionType::OpeningBalance) {
            return $common;
        }

        $category = FinancialCategory::where('direction', $type->value)->find($data['category_id']);
        $this->ensure($category !== null && ($category->is_active || $category->id === $presentCategory), 'category_id', "Choose an active category of {$type->value}.");
        $this->ensure($category->id !== FinancialSetup::first()?->assistance_category_id, 'category_id', self::RESERVED);
        $branch = $accounts[0]->branch_id ?? $data['branch_id'];
        $this->ensure($branch === null || $accounts[0]->branch_id !== null || Branch::active()->whereKey($branch)->exists(), 'branch_id', 'Choose an active branch.');

        return [...$common, ...array_intersect_key($data, ['method' => 1, 'counterparty_name' => 1]), 'category_id' => $category->id, 'branch_id' => $branch];
    }

    private function categorizedRules(FinancialAccount $account): array
    {
        return [
            'category_id' => ['required', 'uuid'],
            'method' => ['required', Rule::enum(PaymentMethod::class)->only(PaymentMethod::for($account->type))],
            'counterparty_name' => ['nullable', 'string', 'max:255'],
            // Named for an account of the whole organization, even if null, so that it is not forgotten.
            'branch_id' => $account->branch_id === null ? ['present', 'nullable', 'uuid'] : ['nullable', Rule::in([$account->branch_id])],
        ];
    }

    private function lockDraft(FinancialTransaction $transaction): FinancialTransaction
    {
        // Null once it is posted or cancelled, because PostgreSQL protects it from changes.
        $draft = FinancialTransaction::whereKey($transaction->id)->lockForUpdate()->first();
        $this->ensure($draft?->status === TransactionStatus::Draft, 'status', 'This is only possible for a draft.');

        return $draft;
    }

    /** The draft that reverses the opening balance which the transaction replaces. */
    private function lockReversedOpening(FinancialTransaction $transaction, string $reversalId): FinancialTransaction
    {
        $standing = $transaction->type === TransactionType::OpeningBalance && $transaction->reverses_transaction_id === null
            ? FinancialTransaction::standingOpeningOf($transaction->accountIds()[0])->first() : null;
        $reversal = $standing === null ? null : FinancialTransaction::whereKey($reversalId)->where('status', TransactionStatus::Draft)
            ->where('reverses_transaction_id', $standing->id)->lockForUpdate()->first();
        $this->ensure($reversal !== null, 'with_reversal_id', 'Choose the draft that reverses the present opening balance of this account.');

        return $reversal;
    }

    /**
     * Also that finance is set up, and that the category is not reserved.
     *
     * @param  list<FinancialTransaction>  $drafts
     */
    protected function ensureBooksAreOpen(array $drafts): void
    {
        // Shared with other postings; a closing waits for it. Taken before the number, always in this order.
        DB::select('select pg_advisory_xact_lock_shared(hashtextextended(?, 0))', [$this->closingLock()]);
        // The same for the rules on evidence, which PostgreSQL applies.
        DB::select('select pg_advisory_xact_lock_shared(hashtextextended(?, 0))', ["financial_document_rules:{$this->context->id()}"]);
        $closed = FinancialClosing::closedThrough();
        $setup = FinancialSetup::first();

        foreach ($drafts as $draft) {
            // Mistakes that were posted earlier could otherwise prevent any setup.
            $this->ensure($setup !== null || $draft->reversal_kind === ReversalKind::Correction, 'status', 'Before finance is set up, only corrections are posted.');
            $this->ensure($draft->reverses_transaction_id !== null || $draft->assistance_distribution_id !== null || $draft->category_id === null
                || $draft->category_id !== $setup->assistance_category_id, 'category_id', self::RESERVED);
            $this->ensure($closed === null || $draft->transaction_date->toDateString() > $closed, 'transaction_date',
                "The books are closed through {$closed}. ".($draft->reverses_transaction_id === null ? 'Change the date.' : 'Cancel this reversal and record it again.'));
        }
    }

    /** Never asked of a reversal or assistance, where the money has changed hands already. */
    private function ensureHasEvidence(FinancialTransaction $transaction): void
    {
        $isNeeded = DB::table('financial_transaction_requirements')->where('financial_transaction_id', $transaction->id)->value('mode') === 'before_posting';
        $this->ensure(! $isNeeded || DB::table('document_evidence')->where('financial_transaction_id', $transaction->id)->where('counts', true)->exists(),
            'documents', 'Someone must accept a document as evidence before this is posted.');
    }

    protected function ensureCanTake(FinancialAccount $account, FinancialTransaction $transaction, ?FinancialTransaction $reversal): void
    {
        $this->ensure($account->is_active, 'account', 'This account is not active.');
        $date = $transaction->transaction_date->toDateString();
        $isOpening = $transaction->type === TransactionType::OpeningBalance;

        if ($isOpening && $transaction->reverses_transaction_id === null) {
            $this->ensure($reversal !== null || FinancialTransaction::standingOpeningOf($account->id)->doesntExist(),
                'type', 'This account already has an opening balance. Post this together with a reversal of it.');
            $this->ensure(FinancialTransaction::touching(FinancialAccount::whereKey($account->id))->where('type', '<>', TransactionType::OpeningBalance)
                ->standingBefore($date)->doesntExist(), 'transaction_date', 'There are transactions before this date.');
        } elseif (! $isOpening) {
            $this->ensure(FinancialTransaction::standingOpeningOf($account->id)->where('transaction_date', '>', $date)->doesntExist(),
                'transaction_date', 'The date must not be before the opening balance.');
        }

        $change = $transaction->changeOf($account) + ($reversal?->changeOf($account) ?? 0);
        $this->ensure($change >= 0 || $account->allows_overdraft || $account->balance() + $change >= 0, 'amount', 'The account does not hold enough money.');
    }

    protected function markPosted(User $actor, FinancialTransaction $draft): void
    {
        $draft->forceFill([
            'status' => TransactionStatus::Posted, 'transaction_number' => $this->nextNumber($draft),
            'posted_by_user_id' => $actor->id, 'posted_at' => now(),
        ])->save();
        $this->log('financial_transaction.posted', $actor, $draft->id);
    }

    /** The lock is held until the end of the request, so numbers neither repeat nor skip. */
    private function nextNumber(FinancialTransaction $transaction): int
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["financial_transaction_number:{$transaction->tenant_id}"]);

        return (int) FinancialTransaction::max('transaction_number') + 1;
    }
}
