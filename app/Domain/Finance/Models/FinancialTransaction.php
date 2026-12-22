<?php

namespace App\Domain\Finance\Models;

use App\Domain\Finance\TransactionStatus;
use App\Domain\Finance\TransactionType;
use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Money entering, leaving or moving between accounts. PostgreSQL refuses changes once it is posted. */
class FinancialTransaction extends Model
{
    use BelongsToTenant, HasUuids;

    /** Set by PostgreSQL. */
    public const CREATED_AT = null;

    protected $guarded = ['*'];

    protected $hidden = ['tenant_id'];

    protected function casts(): array
    {
        return [
            'type' => TransactionType::class, 'status' => TransactionStatus::class, 'transaction_date' => 'date:Y-m-d',
            'amount' => 'decimal:2', 'posted_at' => 'datetime', 'cancelled_at' => 'datetime', 'created_at' => 'datetime',
        ];
    }

    /** Always in the same order, so that locks are taken in the same order. */
    public function accounts(): Builder
    {
        return FinancialAccount::whereKey(array_filter([$this->source_account_id, $this->destination_account_id]))->orderBy('id');
    }

    /** Transactions that touch any of the accounts. */
    public function scopeTouching(Builder $query, Builder $accounts): void
    {
        $query->where(fn (Builder $either) => $either
            ->whereIn('source_account_id', $accounts->clone()->select('id'))
            ->orWhereIn('destination_account_id', $accounts->clone()->select('id')));
    }

    /** @return Collection<int, FinancialAccount> */
    public function lockAccounts(): Collection
    {
        return $this->accounts()->lockForUpdate()->get();
    }
}
