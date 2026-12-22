<?php

namespace App\Domain\Finance\Services;

use App\Domain\Assistance\Quantity;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Finance\TransactionType;
use App\Domain\Identity\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * Drafts and posting. PostgreSQL checks posting as well, whoever does it; the checks here give
 * people a reason they can act on.
 */
class TransactionService extends FinanceService
{
    public const VIEW = 'financial_transactions.view';

    public const POST = 'financial_transactions.post';

    private const CHANGED = 'The transaction was changed by someone else. Reload and try again.';

    /** What an account held when its records here begin. Someone else posts it. */
    public function recordOpeningBalance(User $actor, FinancialAccount $account, array $attributes): FinancialTransaction
    {
        return $this->transaction(function () use ($actor, $account, $attributes) {
            $account = $this->lockAccount($actor, AccountService::MANAGE, $account);
            $this->ensure($account->is_active, 'account', 'This account is not active.');
            $data = Validator::make($attributes, [...$this->openingRules($account), 'client_reference' => ['required', 'uuid']])->validate();

            $transaction = new FinancialTransaction;
            $transaction->forceFill([
                ...$this->openingFields($account, $data), 'client_reference' => $data['client_reference'],
                'type' => TransactionType::OpeningBalance, 'currency' => $account->currency, 'recorded_by_user_id' => $actor->id,
            ])->save();
            $this->record('financial_transaction.recorded', $actor, $transaction->id);

            return $transaction->refresh();
        }, 'client_reference', 'This transaction has already been saved.');
    }

    /** Only by whoever recorded it, so that the person who posts it is always someone else. */
    public function update(User $actor, FinancialTransaction $transaction, array $attributes): FinancialTransaction
    {
        return $this->transaction(function () use ($actor, $transaction, $attributes) {
            $transaction = $this->lockDraft($transaction);
            $account = $this->lockAccount($actor, AccountService::MANAGE, $transaction->accounts()->firstOrFail());

            if ($transaction->recorded_by_user_id !== $actor->id) {
                throw new AuthorizationException('Only the person who recorded this can edit it. Cancel it instead.');
            }

            $transaction->forceFill($this->openingFields($account, Validator::make($attributes, $this->openingRules($account))->validate()));

            if ($transaction->isDirty()) {
                $fields = array_keys($transaction->getDirty());
                $transaction->forceFill(['version' => $transaction->version + 1])->save();
                $this->record('financial_transaction.updated', $actor, $transaction->id, ['fields' => $fields]);
            }

            return $transaction->refresh();
        }, 'status', self::CHANGED);
    }

    /** Makes a draft count. The version is named, so that nobody posts something they have not seen. */
    public function post(User $actor, FinancialTransaction $transaction, array $attributes): FinancialTransaction
    {
        return $this->transaction(function () use ($actor, $transaction, $attributes) {
            $transaction = $this->lockDraft($transaction);
            $accounts = $transaction->lockAccounts();
            $accounts->each(fn (FinancialAccount $account) => Gate::forUser($actor)->authorize(self::POST, $account));

            if ($transaction->type->needsTwoPeople() && $transaction->recorded_by_user_id === $actor->id) {
                throw new AuthorizationException('Someone else must post what you recorded.');
            }

            $version = Validator::make($attributes, ['version' => ['required', 'integer']])->validate()['version'];
            $this->ensure((int) $version === $transaction->version, 'version', self::CHANGED);
            $accounts->each(fn (FinancialAccount $account) => $this->ensureCanTake($transaction, $account));

            $transaction->forceFill([
                'status' => TransactionStatus::Posted, 'transaction_number' => $this->nextNumber($transaction),
                'posted_by_user_id' => $actor->id, 'posted_at' => now(),
            ])->save();
            $this->record('financial_transaction.posted', $actor, $transaction->id);

            return $transaction->refresh();
        }, 'status', self::CHANGED);
    }

    /** By whoever recorded it, or someone who could post it. It stays visible. */
    public function cancel(User $actor, FinancialTransaction $transaction): FinancialTransaction
    {
        return $this->transaction(function () use ($actor, $transaction) {
            $transaction = $this->lockDraft($transaction);

            foreach ($transaction->accounts()->get() as $account) {
                Gate::forUser($actor)->authorize($transaction->recorded_by_user_id === $actor->id ? AccountService::MANAGE : self::POST, $account);
            }

            $transaction->forceFill(['status' => TransactionStatus::Cancelled, 'cancelled_by_user_id' => $actor->id, 'cancelled_at' => now()])->save();
            $this->record('financial_transaction.cancelled', $actor, $transaction->id);

            return $transaction->refresh();
        }, 'status', self::CHANGED);
    }

    private function lockDraft(FinancialTransaction $transaction): FinancialTransaction
    {
        // Null once it is posted or cancelled, because PostgreSQL protects it from changes.
        $draft = FinancialTransaction::whereKey($transaction->id)->lockForUpdate()->first();
        $this->ensure($draft?->status === TransactionStatus::Draft, 'status', 'This is only possible for a draft.');

        return $draft;
    }

    private function ensureCanTake(FinancialTransaction $transaction, FinancialAccount $account): void
    {
        $this->ensure($account->is_active, 'account', 'This account is not active.');
        $date = $transaction->transaction_date->toDateString();
        $posted = fn () => DB::table('financial_movements')->where('financial_account_id', $account->id);

        if ($transaction->type === TransactionType::OpeningBalance) {
            $this->ensure($posted()->where('type', 'opening_balance')->doesntExist(), 'type', 'This account already has an opening balance.');
            $this->ensure($posted()->where('transaction_date', '<', $date)->doesntExist(), 'transaction_date', 'There are transactions before this date.');
        } else {
            $this->ensure($posted()->where('type', 'opening_balance')->where('transaction_date', '>', $date)->doesntExist(),
                'transaction_date', 'The date must not be before the opening balance.');
        }

        $this->ensure($account->id !== $transaction->source_account_id || $account->allows_overdraft
            || $account->balance() >= Quantity::hundredths($transaction->amount), 'amount', 'The account does not hold enough money.');
    }

    private function openingRules(FinancialAccount $account): array
    {
        return [
            'amount' => ['required', ...Quantity::rules()],
            'transaction_date' => ['required', 'date_format:Y-m-d', 'after:1900-01-01', "before_or_equal:{$this->today()}"],
            'is_overdrawn' => $account->allows_overdraft ? ['sometimes', 'required', 'boolean'] : ['sometimes', 'required', 'declined'],
            'description' => ['nullable', 'string', 'max:500'],
            'reference' => ['nullable', 'string', 'max:100'],
        ];
    }

    private function openingFields(FinancialAccount $account, array $data): array
    {
        $isOverdrawn = filter_var($data['is_overdrawn'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return [
            ...array_intersect_key($data, ['amount' => 1, 'transaction_date' => 1, 'description' => 1, 'reference' => 1]),
            'source_account_id' => $isOverdrawn ? $account->id : null,
            'destination_account_id' => $isOverdrawn ? null : $account->id,
        ];
    }

    /** The lock is held until the end of the request, so numbers neither repeat nor skip. */
    private function nextNumber(FinancialTransaction $transaction): int
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["financial_transaction_number:{$transaction->tenant_id}"]);

        return (int) FinancialTransaction::max('transaction_number') + 1;
    }
}
