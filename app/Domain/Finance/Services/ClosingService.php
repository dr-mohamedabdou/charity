<?php

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Models\FinancialClosing;
use App\Domain\Finance\Models\FinancialSetup;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/** Protects past days from new transactions, for every account and branch at once. */
class ClosingService extends FinanceService
{
    public const CLOSE = 'financial_periods.close';

    /** @return Collection<int, FinancialClosing> The latest first. */
    public function history(User $actor): Collection
    {
        $this->authorize($actor);

        return FinancialClosing::orderByDesc('number')->get();
    }

    public function close(User $actor, array $attributes): FinancialClosing
    {
        return $this->change($actor, 'closed', function (?string $present) use ($attributes) {
            $through = Validator::make($attributes, [
                // Today stays open, so that there is always an open day for corrections.
                'closed_through' => ['required', 'date_format:Y-m-d', 'after:1900-01-01', "before:{$this->today()}", ...($present === null ? [] : ["after:{$present}"])],
            ])->validate()['closed_through'];

            $this->ensureDraftsAreKnown($attributes, $through);
            $this->ensureNegativeAccountsAreKnown($attributes, $present, $through);

            return ['closed_through' => $through];
        });
    }

    /** From the day after the date given, or everything if it is null. */
    public function reopen(User $actor, array $attributes): FinancialClosing
    {
        return $this->change($actor, 'reopened', function (?string $present) use ($attributes) {
            $this->ensure($present !== null, 'closed_through', 'The books are not closed.');
            $earliest = FinancialSetup::first()?->lastDayBefore();

            return Validator::make($attributes, [
                // The days before the start of finance stay closed.
                'closed_through' => ['present', $earliest === null ? 'nullable' : 'required', 'date_format:Y-m-d', 'after_or_equal:'.($earliest ?? '1900-01-02'), "before:{$present}"],
                'reason' => ['required', 'string', 'max:2000'],
            ])->validate();
        });
    }

    /** @param  callable(?string): array  $fields  Receives the last closed day. */
    private function change(User $actor, string $event, callable $fields): FinancialClosing
    {
        $this->authorize($actor);

        return $this->transaction(function () use ($actor, $event, $fields) {
            $this->lockClosing();

            return $this->save($actor, $event, $fields(FinancialClosing::closedThrough()));
        }, 'closed_through', 'The books were closed or opened by someone else. Reload and try again.');
    }

    /** The same lock as PostgreSQL takes, but before looking at what is there now. */
    protected function lockClosing(): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$this->closingLock()]);
    }

    protected function save(User $actor, string $event, array $fields): FinancialClosing
    {
        $closing = new FinancialClosing;
        $closing->forceFill([...$fields, 'closed_by_user_id' => $actor->id])->save();
        $this->log("financial_closing.{$event}", $actor, $closing->id);

        return $closing->refresh();
    }

    /** Drafts can no longer be posted with these dates, so nobody closes without knowing of them. */
    protected function ensureDraftsAreKnown(array $attributes, string $through): void
    {
        $drafts = FinancialTransaction::where('status', TransactionStatus::Draft)->where('transaction_date', '<=', $through)->count();
        $known = Validator::make($attributes, ['pending_drafts' => ['nullable', 'integer']])->validate()['pending_drafts'] ?? 0;
        $this->ensure((int) $known === $drafts, 'pending_drafts', "Drafts dated in this period: {$drafts}. Have them posted or cancelled first, or confirm this number to close anyway.");
    }

    /**
     * Only the present balance is checked when something is posted. Nobody can have held less than nothing, so
     * if an account did at the end of a day, a date is wrong. A bank account may be overdrawn, and is left out.
     */
    private function ensureNegativeAccountsAreKnown(array $attributes, ?string $present, string $through): void
    {
        $firstDay = $present === null ? null : Date::parse($present)->addDay()->toDateString();
        $negative = DB::select(<<<'SQL'
            select a.code, min(greatest(d.day, ?::date)) as day
            from (
                select financial_account_id, transaction_date as day,
                    sum(sum(change)) over (partition by financial_account_id order by transaction_date) as balance,
                    lead(transaction_date) over (partition by financial_account_id order by transaction_date) as next_day
                from financial_movements where tenant_id = ? group by financial_account_id, transaction_date
            ) d join financial_accounts a on a.tenant_id = ? and a.id = d.financial_account_id
            where a.type <> 'bank' and d.balance < 0 and d.day <= ? and (d.next_day is null or ?::date is null or d.next_day > ?::date)
            group by a.code order by a.code
            SQL, [$firstDay, $this->context->id(), $this->context->id(), $through, $firstDay, $firstDay]);
        $known = Validator::make($attributes, ['negative_accounts' => ['nullable', 'integer']])->validate()['negative_accounts'] ?? 0;
        $list = implode(', ', array_map(fn (object $account) => "{$account->code} on {$account->day}", $negative));
        $this->ensure((int) $known === count($negative), 'negative_accounts', $negative === [] ? 'No account was below zero in this period.'
            : 'Accounts below zero in this period: '.count($negative)." ({$list}). Correct the dates first, or confirm this number to close anyway.");
    }

    /** Closing affects every branch, so it needs organization-wide access as well. */
    protected function authorize(User $actor): void
    {
        Gate::forUser($actor)->authorize(self::CLOSE, (new FinancialClosing)->forceFill(['tenant_id' => $this->context->id()]));
    }
}
