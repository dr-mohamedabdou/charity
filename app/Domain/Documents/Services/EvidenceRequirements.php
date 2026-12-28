<?php

namespace App\Domain\Documents\Services;

use App\Domain\Assistance\Quantity;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialClosing;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\SocialAssessment\Services\ChecksInput;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Which transactions need evidence, and which posted ones still lack it. PostgreSQL applies the rules when something is posted. */
class EvidenceRequirements
{
    use ChecksInput;

    public const MANAGE_RULES = 'financial_documents.manage_rules';

    /** What can be asked for. The last two are money that has changed hands already, which must always be recorded. */
    private const MODES = [
        'income' => ['none', 'follow_up', 'before_posting'], 'expense' => ['none', 'follow_up', 'before_posting'], 'transfer' => ['none', 'follow_up', 'before_posting'],
        'opening_balance' => ['none', 'follow_up', 'before_posting'], 'refund' => ['none', 'follow_up'], 'assistance' => ['none', 'follow_up'],
    ];

    public function __construct(
        private readonly AccessControl $access,
        private readonly TenantContext $context,
        private readonly SecurityLog $securityLog,
    ) {}

    /** Every rule there ever was, latest first. */
    public function rules(User $actor): array
    {
        $this->authorizeRules($actor);

        return DB::table('financial_document_rules as r')->select('id', 'number', 'kind', 'amount_from', 'mode', 'created_by_user_id', 'created_at')
            ->selectRaw('not exists (select 1 from financial_document_rules n where n.tenant_id = r.tenant_id and n.kind = r.kind and n.amount_from = r.amount_from and n.number > r.number) as is_current')
            ->orderByDesc('number')->get()->all();
    }

    /** From this moment on, also for drafts that are recorded already. Never for what is posted. */
    public function addRule(User $actor, array $attributes): object
    {
        $this->authorizeRules($actor);
        $kind = Validator::make($attributes, ['kind' => ['required', 'string', Rule::in(array_keys(self::MODES))]])->validate()['kind'];
        $data = Validator::make($attributes, [
            'amount_from' => ['required', ...Quantity::rules('0')],
            'mode' => ['required', 'string', Rule::in(self::MODES[$kind])],
        ])->validate();

        $number = DB::transaction(function () use ($actor, $kind, $data) {
            // The same lock as PostgreSQL takes, but before looking at what is there now.
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["financial_document_rules:{$this->context->id()}"]);
            $present = DB::table('financial_document_rules')->where('kind', $kind)->where('amount_from', $data['amount_from'])->orderByDesc('number')->value('mode');
            $this->ensure($present !== $data['mode'], 'mode', 'This is the rule already.');
            DB::table('financial_document_rules')->insert(['tenant_id' => $this->context->id(), 'kind' => $kind, ...$data, 'created_by_user_id' => $actor->id]);

            return DB::table('financial_document_rules')->max('number');
        });
        $rule = collect($this->rules($actor))->firstWhere('number', $number);
        $this->securityLog->changed('financial_document_rule.added', ['actor_id' => $actor->id, 'entity_type' => 'financial_document_rule', 'entity_id' => $rule->id]);

        return $rule;
    }

    /** What a draft needs by the rules of this moment, or what a posted transaction needed when it was posted. */
    public function of(User $actor, FinancialTransaction $transaction): array
    {
        if (! $transaction->accounts()->get()->contains(fn (FinancialAccount $account) => Gate::forUser($actor)->allows(TransactionService::VIEW, $account))) {
            throw new AuthorizationException;
        }

        $check = DB::table('financial_evidence_checks')->where('financial_transaction_id', $transaction->id)->first();
        $mode = $transaction->status === TransactionStatus::Draft
            ? DB::table('financial_transaction_requirements')->where('financial_transaction_id', $transaction->id)->value('mode') : $check?->mode;

        // Whether there are documents is for people who may see them.
        return ['mode' => $mode ?? 'none', ...($this->access->hasPermission($actor, DocumentAccess::VIEW) ? [
            'was_met_at_posting' => $check?->is_met,
            'has_evidence' => DB::table('document_evidence')->where('financial_transaction_id', $transaction->id)->where('counts', true)->exists(),
        ] : [])];
    }

    /** Posted transactions of one's accounts that need evidence and have none, oldest first. */
    public function missing(User $actor): LengthAwarePaginator
    {
        $accounts = $this->access->limitToBranches(FinancialAccount::query(), $actor)->openTo($actor, TransactionService::VIEW, $this->access);
        $timezone = $this->context->current()->timezone;

        return $this->withoutEvidence()->whereIn('t.id', FinancialTransaction::touching($accounts)->select('id')->toBase())
            ->select('t.id', 't.transaction_number', 't.type', 't.reversal_kind', 't.transaction_date', 't.amount', 't.currency', 'c.mode')
            ->selectRaw('?::date - (t.posted_at at time zone ?)::date as days_since_posting', [now($timezone)->toDateString(), $timezone])
            ->selectRaw('(select count(*) from financial_transaction_documents l where l.tenant_id = t.tenant_id and l.financial_transaction_id = t.id) as documents')
            ->selectRaw("exists (select 1 from financial_transactions r where r.tenant_id = t.tenant_id and r.reverses_transaction_id = t.id and r.status = 'posted') as is_reversed")
            ->orderBy('t.transaction_date')->orderBy('t.transaction_number')->paginate(50);
    }

    /** Of the whole organization, on the days that this closing added. */
    public function missingIn(FinancialClosing $closing): int
    {
        $before = FinancialClosing::where('number', $closing->number - 1)->first()?->closed_through?->toDateString();

        return $this->withoutEvidence()->where('t.transaction_date', '<=', $closing->closed_through->toDateString())
            ->when($before, fn (Builder $query, string $day) => $query->where('t.transaction_date', '>', $day))->count();
    }

    /** Except mistakes that were corrected. */
    private function withoutEvidence(): Builder
    {
        return DB::table('financial_evidence_checks as c')
            ->join('financial_transactions as t', fn ($join) => $join->on('t.tenant_id', 'c.tenant_id')->on('t.id', 'c.financial_transaction_id'))
            ->where('c.mode', '<>', 'none')
            // Nobody has a receipt for a mistake.
            ->whereRaw("not exists (select 1 from financial_transactions m where m.tenant_id = c.tenant_id and m.reverses_transaction_id = c.financial_transaction_id
                and m.status = 'posted' and m.reversal_kind = 'correction')")
            ->whereRaw('not exists (select 1 from document_evidence e where e.tenant_id = c.tenant_id and e.financial_transaction_id = c.financial_transaction_id and e.counts)');
    }

    /** The rules are for every branch. */
    private function authorizeRules(User $actor): void
    {
        if (! $this->access->hasPermission($actor, self::MANAGE_RULES) || ! $this->access->hasOrganizationWideAccess($actor)) {
            throw new AuthorizationException;
        }
    }
}
