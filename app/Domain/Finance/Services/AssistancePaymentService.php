<?php

namespace App\Domain\Finance\Services;

use App\Domain\Assistance\Models\AssistanceRequestItem;
use App\Domain\Assistance\Models\Distribution;
use App\Domain\Assistance\Models\DistributionItem;
use App\Domain\Assistance\Quantity;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialClosing;
use App\Domain\Finance\Models\FinancialSetup;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Finance\ReversalKind;
use App\Domain\Finance\TransactionType;
use App\Domain\Identity\Contracts\BranchScoped;
use App\Domain\Identity\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The financial side of deliveries of money. DistributionService calls it inside its own
 * transaction, so a delivery and its payment are saved together or not at all.
 */
class AssistancePaymentService extends TransactionService
{
    private const PAY = 'financial_transactions.record_expense';

    /** Null until the organization is set up. Then it stays so until the end of the transaction. */
    public function setup(): ?FinancialSetup
    {
        $setup = FinancialSetup::first();

        if ($setup === null) {
            DB::select('select pg_advisory_xact_lock_shared(hashtextextended(?, 0))', [$this->closingLock()]);
            $setup = FinancialSetup::first();
        }

        return $setup;
    }

    /** Goods never are, and vouchers when they are bought or settled. */
    public static function isPaidAtHandover(string $kind, string $method): bool
    {
        return $kind === AssistanceRequestItem::MONEY && $method !== 'voucher';
    }

    public function ensureOpen(string $date): void
    {
        $closed = FinancialClosing::closedThrough();
        $this->ensure($closed === null || $date > $closed, 'distributed_on', "The books are closed through {$closed}. Money is only delivered after that.");
    }

    /** A voucher is not paid from an account, so the right to spend is checked where the family or beneficiary is. */
    public function authorizeVoucher(User $actor, BranchScoped $subject): void
    {
        Gate::forUser($actor)->authorize(self::PAY, $subject);
    }

    /** The account that will pay, locked before anything is saved. */
    public function payer(User $actor, string $accountId, string $method): FinancialAccount
    {
        $account = $this->lockAccounts($actor, self::PAY, [strtolower($accountId)])->first();
        $this->ensure($account->is_active, 'account_id', 'This account is not active.');
        $this->ensure(in_array(PaymentMethod::from($method), PaymentMethod::for($account->type), true), 'account_id', 'This account does not suit the method of delivery.');

        return $account;
    }

    /** For a delivery that has just been saved with its items. */
    public function pay(User $actor, FinancialSetup $setup, Distribution $distribution, FinancialAccount $account): void
    {
        $this->ensureBranch($account, $distribution);
        $payment = new FinancialTransaction;
        $payment->forceFill([
            'type' => TransactionType::Expense, 'amount' => $this->total($distribution), 'currency' => $account->currency,
            'source_account_id' => $account->id, 'category_id' => $setup->assistance_category_id, 'branch_id' => $distribution->branch_id,
            'transaction_date' => $distribution->distributed_on->toDateString(), 'method' => $distribution->delivery_method,
        ]);
        $this->saveAndPost($actor, $distribution, $payment, $account);
    }

    /** What must be said to reverse a delivery of money, for reversing it with undo(). */
    public function reversalInput(FinancialSetup $setup, Distribution $distribution, array $attributes): array
    {
        $isPaid = self::isPaidAtHandover($distribution->kind, $distribution->delivery_method);
        $isRefund = $isPaid && ($attributes['kind'] ?? null) === ReversalKind::Refund->value;
        $start = $setup->starts_on->toDateString();
        $made = $distribution->distributed_on->toDateString();
        $isEarlier = $made < $start;
        $returnedOn = $attributes['returned_on'] ?? null;
        // The money was there again when finance started, so the opening balances already hold it.
        $isIncluded = $isRefund && $isEarlier && Validator::make(['date' => $returnedOn], ['date' => ['required', 'date_format:Y-m-d', "before:{$start}"]])->passes();

        return Validator::make($attributes, [
            'kind' => ['required', Rule::enum(ReversalKind::class)],
            // A correction goes back to the account that paid, on the day of the delivery if it is still open.
            'returned_on' => $isRefund ? ['required', ...($isIncluded ? [] : $this->dateRules()), "after_or_equal:{$made}"] : ['prohibited'],
            'account_id' => $isRefund && ! $isIncluded ? [$isEarlier ? 'required' : 'nullable', 'uuid'] : ['prohibited'],
        ])->validate();
    }

    /** Locks the accounts for undo(). The first is where the money goes; empty if nothing moves. */
    public function accountsToUndo(User $actor, Distribution $distribution, array $data): array
    {
        $payment = $distribution->payment;

        // Without a payment, only a refund names an account.
        if ($payment === null && ! isset($data['account_id'])) {
            return [];
        }

        $target = strtolower($data['account_id'] ?? $payment->source_account_id);
        $accounts = $this->lockAccounts($actor, ReversalService::REVERSE, array_values(array_unique(array_filter([$target, $payment?->source_account_id]))))->keyBy('id');
        $this->ensure($accounts[$target]->is_active, 'account_id', 'This account is not active. Reactivate it first.');
        $this->ensureBranch($accounts[$target], $distribution);

        return [$accounts[$target]];
    }

    /** For a delivery that has just been reversed. The reason stays with the delivery, because it can be personal. */
    public function undo(User $actor, FinancialSetup $setup, Distribution $distribution, FinancialAccount $account, array $data): void
    {
        $payment = $distribution->payment;
        $back = new FinancialTransaction;
        $back->forceFill([
            ...($payment === null ? [
                'type' => TransactionType::Income, 'amount' => $this->total($distribution), 'currency' => $account->currency,
                'category_id' => $setup->refund_category_id, 'branch_id' => $distribution->branch_id,
            ] : [
                ...$payment->only('type', 'amount', 'currency', 'category_id', 'branch_id'),
                'reverses_transaction_id' => $payment->id, 'reversal_kind' => $data['kind'], 'reversal_reason' => 'The delivery was reversed.',
            ]),
            'destination_account_id' => $account->id,
            'transaction_date' => $data['returned_on'] ?? $this->correctionDate($payment),
        ]);
        $this->saveAndPost($actor, $distribution, $back, $account);
    }

    /** The income from a refund that did not happen, with its account locked. Null if there was none. */
    public function lockIncomeToCorrect(User $actor, Distribution $replaced): ?FinancialTransaction
    {
        $income = $replaced->payment;

        if ($income === null) {
            return null;
        }

        if ($replaced->reversed_by_user_id === $actor->id) {
            throw new AuthorizationException('Someone else must correct the refund that you recorded.');
        }

        $account = $this->lockAccounts($actor, ReversalService::REVERSE, $income->accountIds())->first();
        $this->ensure($account->is_active, 'account', 'The account that received the refund is not active. Reactivate it first.');

        return $income;
    }

    /** For a refund whose delivery has just been recorded again. The income stays, and a correction undoes it. */
    public function correctIncome(User $actor, Distribution $replaced, FinancialTransaction $income): void
    {
        $correction = new FinancialTransaction;
        $correction->forceFill([
            ...$income->only('type', 'amount', 'currency', 'category_id', 'branch_id'),
            'source_account_id' => $income->destination_account_id, 'transaction_date' => $this->correctionDate($income),
            'reverses_transaction_id' => $income->id, 'reversal_kind' => ReversalKind::Correction, 'reversal_reason' => 'The delivery was recorded again.',
        ]);
        $this->saveAndPost($actor, $replaced, $correction, FinancialAccount::findOrFail($income->destination_account_id));
    }

    private function saveAndPost(User $actor, Distribution $distribution, FinancialTransaction $transaction, FinancialAccount $account): void
    {
        $transaction->forceFill(['assistance_distribution_id' => $distribution->id, 'client_reference' => (string) Str::uuid(), 'recorded_by_user_id' => $actor->id])->save();
        $this->ensureBooksAreOpen([$transaction]);
        $this->ensureCanTake($account, $transaction, null);
        $this->markPosted($actor, $transaction);
    }

    private function ensureBranch(FinancialAccount $account, Distribution $distribution): void
    {
        $this->ensure(in_array($account->branch_id, [null, $distribution->branch_id], true), 'account_id', 'Choose an account of the branch of the delivery, or of the organization.');
    }

    private function total(Distribution $distribution): string
    {
        return Quantity::format(DistributionItem::where('distribution_id', $distribution->id)->pluck('quantity')->sum(Quantity::hundredths(...)));
    }
}
