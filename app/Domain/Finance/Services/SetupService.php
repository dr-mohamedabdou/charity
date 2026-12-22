<?php

namespace App\Domain\Finance\Services;

use App\Domain\Assistance\Models\Distribution;
use App\Domain\Finance\Models\FinancialCategory;
use App\Domain\Finance\Models\FinancialClosing;
use App\Domain\Finance\Models\FinancialSetup;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\ReversalKind;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Finance\TransactionType;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Validator;

/**
 * Begins paying deliveries of money from accounts. Earlier deliveries are left as they are: the
 * opening balances, counted after the start, already lack what was given out.
 */
class SetupService extends ClosingService
{
    public function show(User $actor): ?FinancialSetup
    {
        $this->authorize($actor);

        return FinancialSetup::first();
    }

    /** Also closes the books through the day before, for good. */
    public function setUp(User $actor, array $attributes): FinancialSetup
    {
        $this->authorize($actor);

        return $this->transaction(function () use ($actor, $attributes) {
            $this->lockClosing();
            $this->ensure(FinancialSetup::doesntExist(), 'starts_on', 'This organization is already set up.');
            $data = Validator::make($attributes, [
                'starts_on' => ['required', 'date_format:Y-m-d', 'after:1900-01-02', "before_or_equal:{$this->today()}"],
                'assistance_category_id' => ['required', 'uuid'],
                'refund_category_id' => ['required', 'uuid'],
            ])->validate();
            $start = $data['starts_on'];

            foreach (['assistance_category_id' => TransactionType::Expense, 'refund_category_id' => TransactionType::Income] as $field => $type) {
                $this->ensure(FinancialCategory::whereKey($data[$field])->where('direction', $type->value)->where('is_active', true)->exists(),
                    $field, "Choose an active category of {$type->value}.");
            }

            $this->ensure(Distribution::where('kind', 'money')->where('delivery_method', '<>', 'voucher')->whereNull('reversed_at')->where('distributed_on', '>=', $start)->doesntExist(),
                'starts_on', 'Money was already delivered on or after this day. Choose a later one.');
            $this->ensure($this->standingBefore($start)->doesntExist(),
                'starts_on', 'Transactions were already posted before this day. Choose an earlier one, or correct them first.');
            $lastDay = Date::parse($start)->subDay()->toDateString();
            $this->ensureDraftsAreKnown($attributes, $lastDay);

            if (FinancialClosing::closedThrough() < $lastDay) {
                $this->save($actor, 'closed', ['closed_through' => $lastDay]);
            }

            $setup = new FinancialSetup;
            $setup->forceFill([...$data, 'set_up_by_user_id' => $actor->id])->save();
            $this->log('financial_setup.completed', $actor, $setup->id);

            return $setup->refresh();
        }, 'starts_on', 'This organization is already set up.');
    }

    /** Posted earlier, except mistakes that were corrected earlier as well. */
    private function standingBefore(string $start): Builder
    {
        return FinancialTransaction::where('status', TransactionStatus::Posted)->where('transaction_date', '<', $start)
            ->where(fn (Builder $query) => $query->whereNull('reversal_kind')->orWhere('reversal_kind', ReversalKind::Refund))
            ->whereDoesntHave('reversal', fn (Builder $reversal) => $reversal->where('status', TransactionStatus::Posted)
                ->where('reversal_kind', ReversalKind::Correction)->where('transaction_date', '<', $start));
    }
}
