<?php

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\SocialAssessment\Services\ChecksInput;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;

abstract class FinanceService
{
    use ChecksInput;

    public function __construct(
        protected readonly AccessControl $access,
        protected readonly TenantContext $context,
        private readonly SecurityLog $log,
    ) {}

    /** The account, locked so that its balance and status stay as they are. */
    protected function lockAccount(User $actor, string $permission, FinancialAccount $account): FinancialAccount
    {
        $account = FinancialAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
        Gate::forUser($actor)->authorize($permission, $account);

        return $account;
    }

    protected function today(): string
    {
        return now($this->context->current()->timezone)->toDateString();
    }

    /** IDs and field names only: never names, numbers of accounts or amounts. */
    protected function record(string $event, User $actor, string $entityId, array $details = []): void
    {
        $this->log->changed($event, ['actor_id' => $actor->id, 'entity_type' => strtok($event, '.'), 'entity_id' => $entityId, ...$details]);
    }
}
