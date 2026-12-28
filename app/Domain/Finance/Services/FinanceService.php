<?php

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialClosing;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\SocialAssessment\Services\ChecksInput;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

abstract class FinanceService
{
    use ChecksInput;

    protected const ALREADY_SAVED = 'This transaction has already been saved.';

    public function __construct(
        protected readonly AccessControl $access,
        protected readonly TenantContext $context,
        private readonly SecurityLog $securityLog,
    ) {}

    /** The account, locked so that its balance and status stay as they are. */
    protected function lockAccount(User $actor, string $permission, FinancialAccount $account): FinancialAccount
    {
        $account = FinancialAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
        Gate::forUser($actor)->authorize($permission, $account);

        return $account;
    }

    /**
     * Several accounts, always locked in the same order, so that opposite transfers do not block each other.
     *
     * @param  list<string>  $ids
     * @return Collection<int, FinancialAccount>
     */
    protected function lockAccounts(User $actor, string $permission, array $ids): Collection
    {
        $accounts = FinancialAccount::whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        $this->ensure($accounts->count() === count($ids), 'account', 'Choose an existing account.');

        return $accounts->each(fn (FinancialAccount $account) => Gate::forUser($actor)->authorize($permission, $account));
    }

    /** Chosen by the client, so that sending the same thing twice saves it once. */
    protected function clientReference(array $attributes): string
    {
        return Validator::make($attributes, ['client_reference' => ['required', 'uuid']])->validate()['client_reference'];
    }

    protected function dateRules(): array
    {
        // The day after the last closed one is the first that can be used.
        return ['date_format:Y-m-d', 'after:'.(FinancialClosing::closedThrough() ?? '1900-01-01'), "before_or_equal:{$this->today()}"];
    }

    /** Names the lock between closing the books, which needs it alone, and posting, which shares it. */
    protected function closingLock(): string
    {
        return "financial_closing:{$this->context->id()}";
    }

    /** The original's date, or the first open day if that is closed by now. */
    protected function correctionDate(FinancialTransaction $original): string
    {
        $date = $original->transaction_date->toDateString();
        $closed = FinancialClosing::closedThrough();

        return $closed !== null && $date <= $closed ? Date::parse($closed)->addDay()->toDateString() : $date;
    }

    protected function today(): string
    {
        return now($this->context->current()->timezone)->toDateString();
    }

    /** IDs and field names only: never names, numbers of accounts or amounts. */
    protected function log(string $event, User $actor, ?string $entityId, array $details = []): void
    {
        $this->securityLog->changed($event, ['actor_id' => $actor->id, 'entity_type' => strtok($event, '.'), 'entity_id' => $entityId, ...$details]);
    }
}
