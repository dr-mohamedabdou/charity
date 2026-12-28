<?php

namespace App\Domain\Finance\Services;

use App\Domain\Assistance\Models\Distribution;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialCategory;
use App\Domain\Finance\Models\FinancialClosing;
use App\Domain\Finance\Models\FinancialSetup;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Finance\TransactionType;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Branch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use LogicException;

/**
 * Totals and statements, worked out from what was posted. Nothing is stored.
 *
 * Everything depends on the date of a transaction and on its number, neither of which ever changes. So a
 * report of closed days stays the same, and one that names a closing shows what was known at that time.
 * PostgreSQL adds the amounts, exactly.
 */
class ReportService extends FinanceService
{
    /** Totals of one's branches, whichever account paid. */
    public const VIEW = 'financial_reports.view';

    private const VIEW_BALANCES = 'financial_accounts.view_balances';

    private const VIEW_DELIVERIES = 'assistance_distributions.view';

    /** Reports that list every transaction or delivery cover at most this many days. */
    private const MAX_DAYS = 366;

    /** Lists are read in pages. Totals and balances always cover all of them. */
    private const MAX_PER_PAGE = 500;

    /** Income or expenses: what was recorded, and what its reversals took back. */
    private const FIGURES = <<<'SQL'
        coalesce(sum(amount) filter (where reverses_transaction_id is null), 0)::numeric(20, 2) as recorded,
        coalesce(sum(amount) filter (where reversal_kind = 'correction'), 0)::numeric(20, 2) as corrected,
        coalesce(sum(amount) filter (where reversal_kind = 'refund'), 0)::numeric(20, 2) as refunded,
        coalesce(sum(case when reverses_transaction_id is null then amount else -amount end), 0)::numeric(20, 2) as total
        SQL;

    /** Every movement of one account with the balance after it, for someone who may use the account. */
    public function statement(User $actor, FinancialAccount $account, array $input): array
    {
        $this->ensureSnapshot();
        Gate::forUser($actor)->authorize(self::VIEW_BALANCES, $account);
        Gate::forUser($actor)->authorize(TransactionService::VIEW, $account);
        $period = $this->period(['branch_id' => ['prohibited']], $input, isDetailed: true);

        $figures = DB::table('financial_movements')->where('tenant_id', $this->context->id())->where('financial_account_id', $account->id)
            ->where('transaction_date', '<=', $period['to'])
            ->when($period['last_number'] !== null, fn ($query) => $query->where('transaction_number', '<=', $period['last_number']))
            ->selectRaw(<<<'SQL'
                coalesce(sum(change) filter (where transaction_date < ?), 0)::numeric(20, 2) as opening,
                coalesce(sum(change) filter (where transaction_date >= ? and change > 0), 0)::numeric(20, 2) as "in",
                coalesce(-sum(change) filter (where transaction_date >= ? and change < 0), 0)::numeric(20, 2) as out,
                coalesce(sum(change), 0)::numeric(20, 2) as closing,
                count(*) filter (where transaction_date >= ?) as lines
                SQL, array_fill(0, 4, $period['from']))->first();

        $statement = [
            ...$this->heading($period),
            'account' => $account->only('id', 'code', 'name', 'type', 'branch_id'),
            'opening_balance' => $figures->opening, 'total_in' => $figures->in, 'total_out' => $figures->out, 'closing_balance' => $figures->closing,
            ...$this->paging($period, $figures->lines), 'transactions' => $this->lines($actor, $account, $period, $figures->opening),
        ];
        $this->logView('financial_account.statement_viewed', $actor, $account->id, $period, ['with_names' => $this->access->hasPermission($actor, TransactionService::VIEW_SENSITIVE)]);

        return $statement;
    }

    /** What each account held at the end of a day, for the accounts whose balance the user may see. */
    public function balances(User $actor, array $input): array
    {
        $this->ensureSnapshot();
        Gate::forUser($actor)->authorize(self::VIEW_BALANCES);
        $data = Validator::make($input, ['as_of' => ['sometimes', 'required', ...$this->dayRules()], ...$this->closingRules()])->validate();
        $books = $this->books($data['as_of'] ??= $this->today(), $data['closing_id'] ?? null);
        $isPresent = $data['as_of'] === $this->today();

        $open = fn () => $this->access->limitToBranches(FinancialAccount::query(), $actor)->openTo($actor, self::VIEW_BALANCES, $this->access);
        $rows = $open()->toBase()
            ->leftJoin('financial_movements as m', function ($join) use ($data, $books) {
                $join->on('m.tenant_id', 'financial_accounts.tenant_id')->on('m.financial_account_id', 'financial_accounts.id')->where('m.transaction_date', '<=', $data['as_of']);

                if ($books['last_number'] !== null) {
                    $join->where('m.transaction_number', '<=', $books['last_number']);
                }
            })
            // An account appears from its first transaction, so that the list of a past day does not change.
            ->where(fn ($either) => $either->whereNotNull('m.transaction_id')->when($isPresent, fn ($query) => $query->orWhere('financial_accounts.is_active', true)))
            ->groupByRaw('grouping sets ((financial_accounts.id), (financial_accounts.type), ())')
            ->selectRaw('financial_accounts.id, financial_accounts.type, grouping(financial_accounts.id, financial_accounts.type) as level, coalesce(sum(m.change), 0)::numeric(20, 2) as balance')
            ->get();
        $byAccount = $rows->where('level', 1)->pluck('balance', 'id');
        $drafts = $isPresent ? $this->drafts($byAccount->keys()->all()) : null;

        return [
            ...$this->heading(['as_of' => $data['as_of'], ...$books]),
            // Whoever sees only some accounts has to know that there may be others.
            'scope' => $this->access->hasOrganizationWideAccess($actor) && $this->access->hasPermission($actor, FinancialAccount::OVERSEE) ? 'organization' : 'own_accounts',
            'accounts' => FinancialAccount::whereKey($byAccount->keys())->orderBy('code')->get()->map(fn (FinancialAccount $account) => [
                ...$account->only('id', 'code', 'name', 'type', 'branch_id'), 'balance' => $byAccount[$account->id],
                // Money that may already have moved, although nobody has posted it.
                ...($drafts === null ? [] : ['drafts' => $drafts[$account->id] ?? 0]),
            ])->all(),
            'by_type' => (object) $rows->where('level', 2)->sortBy('type')->pluck('balance', 'type')->all(),
            'total' => $rows->firstWhere('level', 3)?->balance ?? '0.00',
        ];
    }

    /** Income or expenses by category and by branch. Transfers and opening balances are neither. */
    public function entries(User $actor, TransactionType $type, array $input): array
    {
        $period = $this->authorizedPeriod($actor, $input);
        $rows = $this->posted($actor, $period)->where('type', $type)
            ->groupByRaw('grouping sets ((category_id), (branch_id), ())')
            ->selectRaw('category_id, branch_id, grouping(category_id, branch_id) as level, '.self::FIGURES)->get();
        $figures = fn (object $row) => ['recorded' => $row->recorded, 'corrected' => $row->corrected, 'refunded' => $row->refunded, 'total' => $row->total];
        $categories = FinancialCategory::whereKey($rows->where('level', 1)->pluck('category_id'))->get()->keyBy('id');

        return [
            ...$this->heading($period),
            'categories' => $rows->where('level', 1)->map(fn (object $row) => [
                ...$categories[$row->category_id]->only('id', 'code', 'name'), ...$figures($row),
            ])->sortBy('code')->values()->all(),
            'branches' => $this->byBranch($rows->where('level', 2), $figures),
            ...$figures($rows->firstWhere('level', 3)),
        ];
    }

    /** Income less expenses, for each branch and together. */
    public function summary(User $actor, array $input): array
    {
        $period = $this->authorizedPeriod($actor, $input);
        $signed = "case when (type = 'income') = (reverses_transaction_id is null) then amount else -amount end";
        $rows = $this->posted($actor, $period)->whereIn('type', [TransactionType::Income, TransactionType::Expense])
            ->groupByRaw('grouping sets ((branch_id), ())')
            ->selectRaw(<<<SQL
                branch_id, grouping(branch_id) as level,
                coalesce(sum({$signed}) filter (where type = 'income'), 0)::numeric(20, 2) as income,
                coalesce(-sum({$signed}) filter (where type = 'expense'), 0)::numeric(20, 2) as expenses,
                coalesce(-sum({$signed}) filter (where type = 'expense' and assistance_distribution_id is not null), 0)::numeric(20, 2) as assistance,
                coalesce(sum({$signed}), 0)::numeric(20, 2) as net
                SQL)->get();
        // Assistance is a part of the expenses.
        $figures = fn (object $row) => ['income' => $row->income, 'expenses' => $row->expenses, 'assistance_expenses' => $row->assistance, 'net' => $row->net];

        return [...$this->heading($period), 'branches' => $this->byBranch($rows->where('level', 0), $figures), ...$figures($rows->firstWhere('level', 1))];
    }

    /**
     * What was really paid for assistance, and apart from it the money that was handed out without a payment:
     * vouchers from before they had accounts, and deliveries from before finance was set up. Goods have no amount of money.
     */
    public function assistancePayments(User $actor, array $input): array
    {
        $period = $this->authorizedPeriod($actor, $input, isDetailed: true);
        $start = FinancialSetup::first()?->starts_on->toDateString();

        // Without a setup, deliveries can have closed dates. Later, those from before the start can still be recorded again.
        if ($period['last_number'] === null && ($start === null || $period['from'] < $start)) {
            $period = [...$period, 'is_closed' => false, 'closing_id' => null];
        }

        $paid = $this->posted($actor, $period)->whereNotNull('assistance_distribution_id')
            ->groupByRaw('grouping sets ((type, branch_id), (type))')
            ->selectRaw('type, branch_id, grouping(branch_id) as level, '.self::FIGURES)->get();
        $unpaid = $this->deliveries($actor, $period)->whereDoesntHave('payment', $this->isExpense(...))
            ->where(fn (Builder $either) => $either->where('distributed_on', '>=', $period['from'])->orWhereBetween('reversed_on', [$period['from'], $period['to']]))
            ->join('assistance_distribution_items as i', fn ($join) => $join->on('i.tenant_id', 'assistance_distributions.tenant_id')->on('i.distribution_id', 'assistance_distributions.id'))
            ->toBase()->groupByRaw("grouping sets ((delivery_method = 'voucher' and before_voucher_accounts, branch_id), (delivery_method = 'voucher' and before_voucher_accounts))")
            ->selectRaw(<<<'SQL'
                delivery_method = 'voucher' and before_voucher_accounts as is_voucher, branch_id, grouping(branch_id) as level,
                coalesce(sum(i.quantity) filter (where distributed_on >= ?), 0)::numeric(20, 2) as delivered,
                coalesce(sum(i.quantity) filter (where reversed_on between ? and ?), 0)::numeric(20, 2) as reversed,
                (coalesce(sum(i.quantity) filter (where distributed_on >= ?), 0) - coalesce(sum(i.quantity) filter (where reversed_on between ? and ?), 0))::numeric(20, 2) as total
                SQL, [$period['from'], $period['from'], $period['to'], $period['from'], $period['from'], $period['to']])->get();

        $of = function (int $level, ?string $branchId) use ($paid, $unpaid) {
            $in = fn (Collection $rows) => $rows->where('level', $level)->where('branch_id', $branchId);
            $ledger = fn (TransactionType $type) => $in($paid)->firstWhere('type', $type->value);
            $handedOut = fn (bool $isVoucher) => $in($unpaid)->firstWhere('is_voucher', $isVoucher);
            $figures = fn (?object $row, array $names) => array_combine($names, array_map(fn (string $name) => $row?->{$name} ?? '0.00', $names));

            return [
                'paid' => $figures($ledger(TransactionType::Expense), ['recorded', 'corrected', 'refunded', 'total']),
                // Income, because the delivery itself was never an expense.
                'returned_from_before_start' => $ledger(TransactionType::Income)->total ?? '0.00',
                'vouchers' => $figures($handedOut(true), ['delivered', 'reversed', 'total']),
                'not_recorded' => $figures($handedOut(false), ['delivered', 'reversed', 'total']),
            ];
        };
        $branches = $paid->where('level', 0)->concat($unpaid->where('level', 0))->unique('branch_id');

        return [
            ...$this->heading($period),
            'branches' => $this->byBranch($branches, fn (object $row) => $of(0, $row->branch_id)),
            ...$of(1, null),
            // Never the recipient. Whoever sees totals does not have to know of single deliveries.
            ...($this->access->hasPermission($actor, self::VIEW_DELIVERIES) ? $this->deliveryLines($actor, $period) : []),
        ];
    }

    /** @return list<array<string, mixed>> In the order of their dates and numbers, which never changes. */
    private function lines(User $actor, FinancialAccount $account, array $period, string $opening): array
    {
        $isSensitive = $this->access->hasPermission($actor, TransactionService::VIEW_SENSITIVE);
        $change = 'case when t.destination_account_id = ? then t.amount else -t.amount end';

        return FinancialTransaction::from('financial_transactions as t')->withoutGlobalScopes()->toBase()
            ->where('t.tenant_id', $this->context->id())->where('t.status', TransactionStatus::Posted->value)
            ->where(fn ($either) => $either->where('t.source_account_id', $account->id)->orWhere('t.destination_account_id', $account->id))
            ->whereBetween('t.transaction_date', [$period['from'], $period['to']])
            ->when($period['last_number'] !== null, fn ($query) => $query->where('t.transaction_number', '<=', $period['last_number']))
            ->leftJoin('financial_categories as c', fn ($join) => $join->on('c.tenant_id', 't.tenant_id')->on('c.id', 't.category_id'))
            ->leftJoin('financial_transactions as original', fn ($join) => $join->on('original.tenant_id', 't.tenant_id')->on('original.id', 't.reverses_transaction_id'))
            // Only a reversal that the period includes: a later one must not change a report of closed days.
            ->leftJoin('financial_transactions as reversal', function ($join) use ($period) {
                $join->on('reversal.tenant_id', 't.tenant_id')->on('reversal.reverses_transaction_id', 't.id')->where('reversal.status', TransactionStatus::Posted->value)
                    ->where('reversal.transaction_date', '<=', $period['to']);

                if ($period['last_number'] !== null) {
                    $join->where('reversal.transaction_number', '<=', $period['last_number']);
                }
            })
            ->leftJoin('assistance_distributions as d', fn ($join) => $join->on('d.tenant_id', 't.tenant_id')->on('d.id', 't.assistance_distribution_id'))
            ->leftJoin('assistance_requests as q', fn ($join) => $join->on('q.tenant_id', 'd.tenant_id')->on('q.id', 'd.assistance_request_id'))
            ->select(['t.id', 't.transaction_number', 't.transaction_date', 't.type', 't.method', 't.description', 't.reference', 't.branch_id', 't.reversal_kind',
                'c.code as category_code', 'c.name as category_name', 'original.transaction_number as reverses_number', 'reversal.transaction_number as reversed_by_number',
                'q.request_number as assistance_request_number', ...($isSensitive ? ['t.counterparty_name', 't.reversal_reason'] : [])])
            // The other side of a transfer.
            ->selectRaw("case when t.type = 'transfer' then case when t.source_account_id = ? then t.destination_account_id else t.source_account_id end end as other_account_id", [$account->id])
            ->selectRaw('case when t.destination_account_id = ? then t.amount end as "in", case when t.source_account_id = ? then t.amount end as out', [$account->id, $account->id])
            ->selectRaw("(?::numeric + sum({$change}) over (order by t.transaction_date, t.transaction_number))::numeric(20, 2) as balance", [$opening, $account->id])
            ->orderBy('t.transaction_date')->orderBy('t.transaction_number')
            // Balances are worked out before the page is taken.
            ->forPage($period['page'], $period['per_page'])->get()->map(fn (object $row) => (array) $row)->all();
    }

    /** @return array<string, mixed> Deliveries of money made in the period, for whoever can open their requests now. */
    private function deliveryLines(User $actor, array $period): array
    {
        // The totals follow the branch of the delivery. Its request follows the family, which may have moved since.
        $deliveries = $this->deliveries($actor, $period)->where('distributed_on', '>=', $period['from'])
            ->whereHas('request', fn (Builder $request) => $request->reachableBy($actor));
        $this->logView('financial_report.deliveries_viewed', $actor, null, $period, ['branch_id' => $period['branch_id']]);

        return [...$this->paging($period, $deliveries->count()), 'deliveries' => $deliveries
            ->with(['request:id,tenant_id,request_number', 'payment.reversal'])->withSum('items as amount', 'quantity')->orderBy('distributed_on')->orderBy('created_at')->orderBy('id')
            ->forPage($period['page'], $period['per_page'])->get()->map(function (Distribution $delivery) use ($period) {
                $payment = $delivery->payment?->type === TransactionType::Expense ? $delivery->payment : null;
                $reversal = $payment?->reversal;
                $reversedOn = $payment === null ? $delivery->reversed_on?->toDateString() : $reversal?->transaction_date->toDateString();
                $isIncluded = $reversedOn !== null && $reversedOn <= $period['to'] && ($reversal === null || $period['last_number'] === null || $reversal->transaction_number <= $period['last_number']);

                return [
                    'assistance_request_number' => $delivery->request->request_number, 'distributed_on' => $delivery->distributed_on->toDateString(),
                    'branch_id' => $delivery->branch_id, 'delivery_method' => $delivery->delivery_method, 'amount' => $delivery->amount,
                    // How it was handed over, which stays true after a reversal.
                    'payment' => match (true) {
                        $payment !== null => 'paid',
                        ! $delivery->isPaidAtHandover() => 'voucher',
                        default => 'not_recorded',
                    },
                    'reversed_on' => $isIncluded ? $reversedOn : null,
                ];
            })->all()];
    }

    /** Who looked at single movements, and at which. Totals are not logged, and neither is what the report shows. */
    private function logView(string $event, User $actor, ?string $entityId, array $period, array $details): void
    {
        $this->log($event, $actor, $entityId, [...array_intersect_key($period, array_flip(['from', 'to', 'page', 'per_page', 'closing_id'])), ...$details]);
    }

    /** Deliveries of money through the end of the period, in the user's branches. */
    private function deliveries(User $actor, array $period): Builder
    {
        return $this->access->limitToBranches(Distribution::query(), $actor)->where('kind', 'money')->where('distributed_on', '<=', $period['to'])
            ->when($period['branch_id'], fn (Builder $query, string $id) => $query->where('branch_id', $id))
            ->when($period['closing_number'], fn (Builder $query, int $number) => $query->where('closings_before', '<', $number));
    }

    /** Transactions of the period in the user's branches. Those of the whole organization need access to all of it. */
    private function posted(User $actor, array $period): QueryBuilder
    {
        return $this->access->limitToBranches(FinancialTransaction::query(), $actor)->where('status', TransactionStatus::Posted)
            ->whereBetween('transaction_date', [$period['from'], $period['to']])
            ->when($period['branch_id'], fn (Builder $query, string $id) => $query->where('branch_id', $id))
            ->when($period['last_number'] !== null, fn (Builder $query) => $query->where('transaction_number', '<=', $period['last_number']))->toBase();
    }

    private function isExpense(Builder $payment): void
    {
        $payment->where('type', TransactionType::Expense);
    }

    /** @return array<string, int> By account. */
    private function drafts(array $accountIds): array
    {
        return DB::table('financial_transactions as t')->where('t.tenant_id', $this->context->id())->where('t.status', TransactionStatus::Draft->value)
            ->crossJoin(DB::raw('lateral unnest(array[t.source_account_id, t.destination_account_id]) as a (id)'))
            ->whereIn('a.id', $accountIds)->groupBy('a.id')->selectRaw('a.id, count(*) as drafts')->pluck('drafts', 'id')->all();
    }

    /** @return list<array<string, mixed>> By code; what belongs to the whole organization comes last, without a branch. */
    private function byBranch(Collection $rows, callable $figures): array
    {
        $branches = Branch::whereKey($rows->pluck('branch_id')->filter())->get()->keyBy('id');

        return $rows->map(fn (object $row) => [
            'branch' => $row->branch_id === null ? null : $branches[$row->branch_id]->only('id', 'code', 'name'), ...$figures($row),
        ])->sortBy(fn (array $row) => [$row['branch'] === null, $row['branch']['code'] ?? ''])->values()->all();
    }

    private function authorizedPeriod(User $actor, array $input, bool $isDetailed = false): array
    {
        $this->ensureSnapshot();
        Gate::forUser($actor)->authorize(self::VIEW);
        $period = $this->period(['branch_id' => ['sometimes', 'required', 'uuid']], $input, $isDetailed);

        // The same answer for a branch that does not exist, or belongs to another organization.
        if ($period['branch_id'] !== null && ! $this->access->hasBranchAccess($actor, $period['branch_id'])) {
            throw new AuthorizationException;
        }

        // Nobody should take the total of some branches for that of the organization.
        $period['scope'] = match (true) {
            $period['branch_id'] !== null => 'branch',
            $this->access->hasOrganizationWideAccess($actor) => 'organization',
            default => 'own_branches',
        };

        return $period;
    }

    /** @return array{from: string, to: string, branch_id: ?string, page: int, per_page: int, is_closed: bool, closing_id: ?string, last_number: ?int, closing_number: ?int} */
    private function period(array $rules, array $input, bool $isDetailed): array
    {
        $data = Validator::make($input, [
            'from' => ['bail', 'required', ...$this->dayRules()], 'to' => ['bail', 'required', ...$this->dayRules(), 'after_or_equal:from'],
            ...$rules, ...$this->closingRules(),
            ...($isDetailed ? ['page' => ['sometimes', 'required', 'integer', 'between:1,1000000'], 'per_page' => ['sometimes', 'required', 'integer', 'between:1,'.self::MAX_PER_PAGE]] : []),
        ])->validate();
        $this->ensure(! $isDetailed || Carbon::parse($data['from'])->diffInDays($data['to']) < self::MAX_DAYS, 'to', 'Choose at most '.self::MAX_DAYS.' days.');

        return ['from' => $data['from'], 'to' => $data['to'], 'branch_id' => $data['branch_id'] ?? null,
            'page' => (int) ($data['page'] ?? 1), 'per_page' => (int) ($data['per_page'] ?? self::MAX_PER_PAGE), ...$this->books($data['to'], $data['closing_id'] ?? null)];
    }

    /**
     * Whether the days are closed, and by which closing. If one is named, only what it covered is counted:
     * what was posted after the books were opened again is left out.
     *
     * @return array{is_closed: bool, closing_id: ?string, last_number: ?int, closing_number: ?int}
     */
    private function books(string $lastDay, ?string $closingId): array
    {
        $closing = $closingId === null ? FinancialClosing::orderByDesc('number')->first() : FinancialClosing::find($closingId);
        $isClosed = $closing?->closed_through !== null && $lastDay <= $closing->closed_through->toDateString();

        if ($closingId !== null) {
            $this->ensure($isClosed, 'closing_id', 'Choose a closing that includes the last day of the report.');
            $this->ensure($closing->last_transaction_number !== null, 'closing_id', 'What this closing covered was not recorded.');
        }

        return [
            // Only an ID that can be sent back.
            'is_closed' => $isClosed, 'closing_id' => $isClosed && $closing->last_transaction_number !== null ? $closing->id : null,
            'last_number' => $closingId === null ? null : $closing->last_transaction_number,
            'closing_number' => $closingId === null ? null : $closing->number,
        ];
    }

    private function heading(array $period): array
    {
        return [...array_diff_key($period, ['page' => 1, 'per_page' => 1, 'last_number' => 1, 'closing_number' => 1]), 'currency' => $this->context->current()->currency_code];
    }

    /** Named as in the other lists. */
    private function paging(array $period, int $total): array
    {
        return ['current_page' => $period['page'], 'per_page' => $period['per_page'], 'last_page' => max(1, (int) ceil($total / $period['per_page'])), 'total' => $total];
    }

    private function dayRules(): array
    {
        return ['date_format:Y-m-d', 'after:1900-01-01', "before_or_equal:{$this->today()}"];
    }

    private function closingRules(): array
    {
        return ['closing_id' => ['sometimes', 'required', 'uuid']];
    }

    /** Otherwise something posted between two queries would appear in one part of a report and not in another. */
    private function ensureSnapshot(): void
    {
        if (DB::scalar("select current_setting('transaction_isolation')") !== 'repeatable read') {
            throw new LogicException('Reports need the tenant:snapshot middleware.');
        }
    }
}
