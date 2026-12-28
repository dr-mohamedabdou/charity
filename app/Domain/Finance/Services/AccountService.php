<?php

namespace App\Domain\Finance\Services;

use App\Domain\Finance\AccountType;
use App\Domain\Finance\Models\AccountAssignment;
use App\Domain\Finance\Models\AccountEvent;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Branch;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Accounts themselves and who may use them, not what they hold. */
class AccountService extends FinanceService
{
    public const MANAGE = 'financial_accounts.manage';

    public function create(User $actor, array $attributes): FinancialAccount
    {
        Gate::forUser($actor)->authorize(self::MANAGE);

        return $this->transaction(function () use ($actor, $attributes) {
            $type = AccountType::tryFrom(is_string($attributes['type'] ?? null) ? $attributes['type'] : '');
            $data = Validator::make($attributes, [
                'type' => ['required', Rule::enum(AccountType::class)],
                'code' => ['required', 'string', 'max:50', 'alpha_dash:ascii'],
                // Named even for an account of the whole organization, so that it is not chosen by mistake.
                'branch_id' => ['present', 'nullable', 'uuid'],
                ...$this->detailRules($type),
                'name' => ['required', 'string', 'max:255'],
            ])->validate();

            $account = (new FinancialAccount)->forceFill([...$data, 'tenant_id' => $this->context->id(), 'currency' => $this->context->current()->currency_code]);
            Gate::forUser($actor)->authorize(self::MANAGE, $account);
            $this->ensure($account->branch_id === null || Branch::active()->whereKey($account->branch_id)->exists(), 'branch_id', 'Choose an active branch.');
            $account->save();
            $this->addEvent($actor, $account, 'created');

            return $account->refresh();
        }, 'code', 'This code is already used.');
    }

    /** The type, branch and currency are permanent, because past transactions depend on them. */
    public function update(User $actor, FinancialAccount $account, array $attributes): FinancialAccount
    {
        return $this->transaction(function () use ($actor, $account, $attributes) {
            $account = $this->lockAccount($actor, self::MANAGE, $account);
            $account->forceFill(Validator::make($attributes, [
                ...array_fill_keys(['type', 'code', 'branch_id', 'currency'], ['prohibited']), ...$this->detailRules($account->type),
            ])->validate());
            $this->ensure($account->allows_overdraft || $account->balance() >= 0, 'allows_overdraft', 'The account is overdrawn.');
            $before = array_intersect_key($account->getRawOriginal(), $account->getDirty());

            if ($before !== []) {
                $account->save();
                $shown = fn (string $field, mixed $value) => $field === 'account_number' ? self::masked($value) : $value;
                $this->addEvent($actor, $account, 'changed', changes: collect($before)
                    ->map(fn ($value, $field) => ['from' => $shown($field, $value), 'to' => $shown($field, $account->{$field})])->all());
            }

            return $account->refresh();
        }, 'name', 'The account was changed by someone else. Reload and try again.');
    }

    public function deactivate(User $actor, FinancialAccount $account, array $attributes): FinancialAccount
    {
        return $this->setActive($actor, $account, false, $attributes);
    }

    public function reactivate(User $actor, FinancialAccount $account, array $attributes): FinancialAccount
    {
        return $this->setActive($actor, $account, true, $attributes);
    }

    /** At most one person at a time is the custodian, who answers for the money. */
    public function assign(User $actor, FinancialAccount $account, array $attributes): AccountAssignment
    {
        return $this->transaction(function () use ($actor, $account, $attributes) {
            $account = $this->lockAccount($actor, self::MANAGE, $account);
            $this->ensure($account->is_active, 'account', 'This account is not active.');
            $data = Validator::make($attributes, ['user_id' => ['required', 'uuid'], 'is_custodian' => ['sometimes', 'required', 'boolean']])->validate();

            $user = User::find($data['user_id']);
            $this->ensure($user !== null && ($account->branch_id === null
                ? $this->access->hasOrganizationWideAccess($user) : $this->access->hasBranchAccess($user, $account->branch_id)),
                'user_id', 'Choose an active user who can reach the account\'s branch.');
            $current = fn () => $account->assignments()->whereNull('ended_at');
            $this->ensure($current()->where('user_id', $user->id)->doesntExist(), 'user_id', 'This user is already assigned.');
            $this->ensure(! ($data['is_custodian'] ?? false) || $current()->where('is_custodian', true)->doesntExist(),
                'is_custodian', 'There is already a custodian. End that assignment first.');

            $assignment = new AccountAssignment;
            $assignment->forceFill([...$data, 'financial_account_id' => $account->id, 'assigned_by_user_id' => $actor->id])->save();
            $this->log('financial_account.assigned', $actor, $account->id, ['user_id' => $user->id]);

            return $assignment->refresh();
        }, 'user_id', 'This user is already assigned.');
    }

    public function endAssignment(User $actor, AccountAssignment $assignment): AccountAssignment
    {
        return $this->transaction(function () use ($actor, $assignment) {
            $account = $this->lockAccount($actor, self::MANAGE, $assignment->account);
            $assignment->refresh();
            $this->ensure($assignment->ended_at === null, 'ended_at', 'This assignment has already ended.');
            $assignment->forceFill(['ended_at' => now(), 'ended_by_user_id' => $actor->id])->save();
            $this->log('financial_account.unassigned', $actor, $account->id, ['user_id' => $assignment->user_id]);

            return $assignment->refresh();
        }, 'ended_at', 'This assignment has already ended.');
    }

    public static function masked(?string $number): ?string
    {
        return $number === null ? null : '…'.(mb_strlen($number) > 8 ? Str::substr($number, -4) : '');
    }

    private function setActive(User $actor, FinancialAccount $account, bool $active, array $attributes): FinancialAccount
    {
        return $this->transaction(function () use ($actor, $account, $active, $attributes) {
            $account = $this->lockAccount($actor, self::MANAGE, $account);
            $reason = Validator::make($attributes, ['reason' => ['required', 'string', 'max:2000']])->validate()['reason'];
            $this->ensure($account->is_active !== $active, 'is_active', 'The account already has this status.');

            if (! $active) {
                $this->ensure($account->balance() === 0, 'is_active', 'The account still holds money. Transfer it first.');
                $this->ensure(FinancialTransaction::where('status', TransactionStatus::Draft)->touching(FinancialAccount::whereKey($account->id))->doesntExist(),
                    'is_active', 'Post or cancel the drafts of this account first.');
            }

            $account->forceFill(['is_active' => $active])->save();
            $this->addEvent($actor, $account, $active ? 'reactivated' : 'deactivated', $reason);

            return $account->refresh();
        }, 'is_active', 'The account was changed by someone else. Reload and try again.');
    }

    private function detailRules(?AccountType $type): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'bank_name' => $type === AccountType::Bank ? ['nullable', 'string', 'max:255'] : ['prohibited'],
            'account_number' => in_array($type, [AccountType::Cashbox, AccountType::Voucher], true) ? ['prohibited'] : ['nullable', 'string', 'max:50'],
            'allows_overdraft' => $type === AccountType::Bank ? ['sometimes', 'required', 'boolean'] : ['prohibited'],
        ];
    }

    private function addEvent(User $actor, FinancialAccount $account, string $event, ?string $reason = null, ?array $changes = null): void
    {
        (new AccountEvent)->forceFill([
            'financial_account_id' => $account->id, 'event' => $event, 'reason' => $reason, 'changes' => $changes, 'actor_user_id' => $actor->id,
        ])->save();
        $this->log("financial_account.{$event}", $actor, $account->id, $changes === null ? [] : ['fields' => array_keys($changes)]);
    }
}
