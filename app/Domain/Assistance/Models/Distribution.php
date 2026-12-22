<?php

namespace App\Domain\Assistance\Models;

use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\AssistancePaymentService;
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
    protected $hidden = ['tenant_id', 'request', 'payment'];

    protected $appends = ['payment_status'];

    protected function casts(): array
    {
        return ['distributed_on' => 'date:Y-m-d', 'created_at' => 'datetime', 'reversed_at' => 'datetime'];
    }

    /** The payment or, for a delivery made before finance was set up, the return of its money. */
    public function payment(): HasOne
    {
        return $this->hasOne(FinancialTransaction::class, 'assistance_distribution_id')->whereNull('reverses_transaction_id');
    }

    protected function paymentStatus(): Attribute
    {
        return Attribute::get(fn () => match (true) {
            ! AssistancePaymentService::isPaidAtHandover($this->kind, $this->delivery_method) => 'no_payment',
            $this->payment === null => 'not_recorded',
            $this->reversed_at !== null => 'returned',
            default => 'paid',
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(DistributionItem::class);
    }
}
