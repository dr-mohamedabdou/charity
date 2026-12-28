<?php

namespace App\Domain\Assistance\Models;

use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\TransactionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** One actual handover. It never changes, but can be reversed once. */
class Distribution extends RequestRecord
{
    /** Set by PostgreSQL. */
    public const CREATED_AT = null;

    protected $table = 'assistance_distributions';

    /** Assistance sees whether a delivery was paid, but not from where. */
    protected $hidden = ['tenant_id', 'request', 'payment', 'reversed_on', 'closings_before', 'before_voucher_accounts'];

    protected $appends = ['payment_status'];

    protected function casts(): array
    {
        return ['distributed_on' => 'date:Y-m-d', 'created_at' => 'datetime', 'reversed_at' => 'datetime', 'returned_on' => 'date:Y-m-d', 'reversed_on' => 'date:Y-m-d', 'before_voucher_accounts' => 'boolean'];
    }

    /** The payment or, for a delivery made before finance was set up, the return of its money. */
    public function payment(): HasOne
    {
        return $this->hasOne(FinancialTransaction::class, 'assistance_distribution_id')->whereNull('reverses_transaction_id');
    }

    protected function paymentStatus(): Attribute
    {
        return Attribute::get(fn () => match (true) {
            ! $this->isPaidAtHandover() => 'no_payment',
            // Income from a refund that did not happen, corrected since.
            $this->payment === null, $this->payment->type === TransactionType::Income && $this->payment->reversal !== null => 'not_recorded',
            $this->reversed_at !== null => 'returned',
            default => 'paid',
        });
    }

    /** Goods never are, and neither were vouchers before they had accounts. */
    public function isPaidAtHandover(): bool
    {
        return $this->kind === AssistanceRequestItem::MONEY && ! ($this->delivery_method === 'voucher' && $this->before_voucher_accounts);
    }

    /** The same as isPaidAtHandover(). */
    public function scopePaidAtHandover(Builder $query): void
    {
        $query->where('kind', AssistanceRequestItem::MONEY)->whereNot(fn (Builder $either) => $either->where('delivery_method', 'voucher')->where('before_voucher_accounts', true));
    }

    public function items(): HasMany
    {
        return $this->hasMany(DistributionItem::class);
    }
}
