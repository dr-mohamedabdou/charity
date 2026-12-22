<?php

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialClosing;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\ReversalKind;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Finance\TransactionType;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Undoes a posted transaction with an opposite one, always in full. To correct a mistake, reverse it
 * and record the right transaction. The reversal is a draft too, which someone else posts.
 */
class ReversalService extends FinanceService
{
    public const REVERSE = 'financial_transactions.reverse';

    public function reverse(User $actor, FinancialTransaction $original, array $attributes): FinancialTransaction
    {
        Gate::forUser($actor)->authorize(self::REVERSE);

        return $this->transaction(function () use ($actor, $original, $attributes) {
            $original->accounts()->get()->each(fn (FinancialAccount $account) => Gate::forUser($actor)->authorize(self::REVERSE, $account));
            $original->refresh();
            $this->ensure($original->status === TransactionStatus::Posted, 'status', 'Only a posted transaction can be reversed. Cancel a draft instead.');
            $this->ensure($original->reverses_transaction_id === null, 'status', 'A reversal cannot be reversed. Record the transaction again instead.');
            $canBeRefunded = in_array($original->type, [TransactionType::Income, TransactionType::Expense], true);
            $isRefund = $canBeRefunded && ($attributes['kind'] ?? null) === ReversalKind::Refund->value;
            $data = Validator::make($attributes, [
                'kind' => ['required', Rule::enum(ReversalKind::class)->only($canBeRefunded ? ReversalKind::cases() : [ReversalKind::Correction])],
                'reason' => ['required', 'string', 'max:2000'],
                'description' => ['nullable', 'string', 'max:500'],
                'reference' => ['nullable', 'string', 'max:100'],
                // A correction has the account of the original, and its date if the books are still open.
                'transaction_date' => $isRefund ? ['required', ...$this->dateRules(), "after_or_equal:{$original->transaction_date->toDateString()}"] : ['prohibited'],
                'account_id' => $isRefund ? ['nullable', 'uuid'] : ['prohibited'],
            ])->validate();

            [$source, $destination] = [$original->destination_account_id, $original->source_account_id];

            if (isset($data['account_id'])) {
                [$source, $destination] = $source === null ? [null, strtolower($data['account_id'])] : [strtolower($data['account_id']), null];
            }

            // Those of the original as well, so that two people cannot reverse it at once.
            $accounts = $this->lockAccounts($actor, self::REVERSE, array_values(array_unique(array_filter([...$original->accountIds(), $source, $destination]))));
            $this->ensure($original->reversal()->doesntExist(), 'status', 'This transaction is already reversed, or a draft reversal is waiting.');
            $used = $accounts->whereIn('id', [$source, $destination]);

            if ($isRefund) {
                $this->ensure(in_array($used->first()->branch_id, [null, $original->branch_id], true), 'account_id', 'Choose an account of the same branch, or of the organization.');
            }

            $used->each(fn (FinancialAccount $account) => $this->ensure($account->is_active, 'account', 'This account is not active. Reactivate it first.'));

            $reversal = new FinancialTransaction;
            $reversal->forceFill([
                ...$original->only('type', 'amount', 'currency', 'category_id', 'branch_id'),
                'source_account_id' => $source, 'destination_account_id' => $destination,
                'transaction_date' => $data['transaction_date'] ?? $this->correctionDate($original),
                'description' => $data['description'] ?? null, 'reference' => $data['reference'] ?? null,
                'reverses_transaction_id' => $original->id, 'reversal_kind' => $data['kind'], 'reversal_reason' => $data['reason'],
                'client_reference' => $this->clientReference($attributes), 'recorded_by_user_id' => $actor->id,
            ])->save();
            $this->log('financial_transaction.reversal_recorded', $actor, $reversal->id, ['reverses_transaction_id' => $original->id]);

            return $reversal->refresh();
        }, 'client_reference', self::ALREADY_SAVED);
    }

    /** The original's date, or the first open day if that is closed by now. */
    private function correctionDate(FinancialTransaction $original): string
    {
        $date = $original->transaction_date->toDateString();
        $closed = FinancialClosing::closedThrough();

        return $closed !== null && $date <= $closed ? Date::parse($closed)->addDay()->toDateString() : $date;
    }
}
