<?php

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Models\FinancialClosing;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Collection;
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

            // Drafts can no longer be posted with these dates, so nobody closes without knowing of them.
            $drafts = FinancialTransaction::where('status', TransactionStatus::Draft)->where('transaction_date', '<=', $through)->count();
            $known = Validator::make($attributes, ['pending_drafts' => ['nullable', 'integer']])->validate()['pending_drafts'] ?? 0;
            $this->ensure((int) $known === $drafts, 'pending_drafts', "Drafts dated in this period: {$drafts}. Have them posted or cancelled first, or confirm this number to close anyway.");

            return ['closed_through' => $through];
        });
    }

    /** From the day after the date given, or everything if it is null. */
    public function reopen(User $actor, array $attributes): FinancialClosing
    {
        return $this->change($actor, 'reopened', function (?string $present) use ($attributes) {
            $this->ensure($present !== null, 'closed_through', 'The books are not closed.');

            return Validator::make($attributes, [
                'closed_through' => ['present', 'nullable', 'date_format:Y-m-d', 'after:1900-01-01', "before:{$present}"],
                'reason' => ['required', 'string', 'max:2000'],
            ])->validate();
        });
    }

    /** @param  callable(?string): array  $fields  Receives the last closed day. */
    private function change(User $actor, string $event, callable $fields): FinancialClosing
    {
        $this->authorize($actor);

        return $this->transaction(function () use ($actor, $event, $fields) {
            // The same lock as PostgreSQL takes, but before looking at what is closed now.
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$this->closingLock()]);
            $closing = new FinancialClosing;
            $closing->forceFill([...$fields(FinancialClosing::closedThrough()), 'closed_by_user_id' => $actor->id])->save();
            $this->log("financial_closing.{$event}", $actor, $closing->id);

            return $closing->refresh();
        }, 'closed_through', 'The books were closed or opened by someone else. Reload and try again.');
    }

    /** Closing affects every branch, so it needs organization-wide access as well. */
    private function authorize(User $actor): void
    {
        Gate::forUser($actor)->authorize(self::CLOSE, (new FinancialClosing)->forceFill(['tenant_id' => $this->context->id()]));
    }
}
