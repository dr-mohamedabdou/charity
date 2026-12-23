<?php

namespace App\Domain\Finance\Models;

use App\Domain\Assistance\Models\Distribution;
use App\Domain\Assistance\Quantity;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Finance\ReversalKind;
use App\Domain\Finance\Services\ReversalService;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Finance\TransactionType;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Money entering, leaving or moving between accounts. PostgreSQL refuses changes once it is posted. */
class FinancialTransaction extends Model
{
    use BelongsToTenant, HasUuids;

    /** Set by PostgreSQL. */
    public const CREATED_AT = null;

    protected $guarded = ['*'];

    /** The last two can be personal; see FinancialTransactionController. */
    protected $hidden = ['tenant_id', 'assistance_distribution_id', 'counterparty_name', 'reversal_reason'];

    protected function casts(): array
    {
        return [
            'type' => TransactionType::class, 'status' => TransactionStatus::class, 'method' => PaymentMethod::class, 'reversal_kind' => ReversalKind::class, 'transaction_date' => 'date:Y-m-d',
            'amount' => 'decimal:2', 'posted_at' => 'datetime', 'cancelled_at' => 'datetime', 'created_at' => 'datetime',
        ];
    }

    /** The reversal of this transaction, posted or still a draft. There is at most one. */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_transaction_id')->where('status', '<>', TransactionStatus::Cancelled);
    }

    /** The delivery of assistance that this pays, or whose money came back. */
    public function distribution(): BelongsTo
    {
        return $this->belongsTo(Distribution::class, 'assistance_distribution_id');
    }

    /** @return list<string> */
    public function accountIds(): array
    {
        return array_values(array_filter([$this->source_account_id, $this->destination_account_id]));
    }

    public function accounts(): Builder
    {
        return FinancialAccount::whereKey($this->accountIds());
    }

    /** What it does to the account's balance, in hundredths. */
    public function changeOf(FinancialAccount $account): int
    {
        return Quantity::hundredths($this->amount) * match ($account->id) {
            $this->source_account_id => -1,
            $this->destination_account_id => 1,
            default => 0,
        };
    }

    /** Income at the counter may be posted by whoever received it, but not its reversal. */
    public function needsTwoPeople(): bool
    {
        return $this->type !== TransactionType::Income || $this->reverses_transaction_id !== null;
    }

    public function recordingPermission(): string
    {
        return $this->reverses_transaction_id === null ? $this->type->recordingPermission() : ReversalService::REVERSE;
    }

    /** The posted opening balance of an account, unless it was reversed. */
    public function scopeStandingOpeningOf(Builder $query, string $accountId): void
    {
        $query->where('type', TransactionType::OpeningBalance)->where('status', TransactionStatus::Posted)->whereNull('reverses_transaction_id')
            ->touching(FinancialAccount::whereKey($accountId))
            ->whereDoesntHave('reversal', fn (Builder $reversal) => $reversal->where('status', TransactionStatus::Posted));
    }

    /** Posted with an earlier date, except mistakes whose correction is dated earlier as well. */
    public function scopeStandingBefore(Builder $query, string $date): void
    {
        $query->where('status', TransactionStatus::Posted)->where('transaction_date', '<', $date)
            ->where(fn (Builder $either) => $either->whereNull('reversal_kind')->orWhere('reversal_kind', ReversalKind::Refund))
            ->whereDoesntHave('reversal', fn (Builder $reversal) => $reversal->where('status', TransactionStatus::Posted)
                ->where('reversal_kind', ReversalKind::Correction)->where('transaction_date', '<', $date));
    }

    /** Transactions that touch any of the accounts. */
    public function scopeTouching(Builder $query, Builder $accounts): void
    {
        $query->where(fn (Builder $either) => $either
            ->whereIn('source_account_id', $accounts->clone()->select('id'))
            ->orWhereIn('destination_account_id', $accounts->clone()->select('id')));
    }
}
