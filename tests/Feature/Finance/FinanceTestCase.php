<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\CategoryService;
use App\Domain\Finance\Services\ReversalService;
use App\Domain\Finance\Services\SetupService;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Beneficiaries\BeneficiariesTestCase;

/** The administrator sets up accounts and records; the poster oversees branch A1 and posts. Everything is invented. */
abstract class FinanceTestCase extends BeneficiariesTestCase
{
    protected User $poster;

    /** Whether finance is set up already, long ago. */
    protected bool $isSetUp = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 12:00:00');
        $this->poster = $this->createUser($this->tenantA, 'poster@a.test', [
            'financial_accounts.view', 'financial_accounts.view_balances', 'financial_accounts.oversee', 'financial_transactions.view', 'financial_transactions.post',
        ], ['A1']);

        if ($this->isSetUp) {
            $this->setUpFinance();
        }
    }

    protected function setUpFinance(): void
    {
        $category = fn (string $direction) => $this->act(CategoryService::class, 'create', $this->admin, ['code' => "SETUP-{$direction}", 'name' => 'n', 'direction' => $direction])->id;
        $this->act(SetupService::class, 'setUp', $this->admin, ['starts_on' => '2000-01-01', 'starts_on_confirmation' => '2000-01-01', 'assistance_category_id' => $category('expense'), 'refund_category_id' => $category('income')]);
    }

    protected function act(string $service, string $method, User $actor, mixed ...$arguments): mixed
    {
        return $this->asTenant($this->tenantA, fn () => $this->app->make($service)->{$method}($actor, ...$arguments));
    }

    /** By default a cashbox of branch A1. */
    protected function account(string $code = 'BOX', array $attributes = [], ?User $actor = null): FinancialAccount
    {
        return $this->act(AccountService::class, 'create', $actor ?? $this->admin, [
            'code' => $code, 'name' => "Account {$code}", 'type' => 'cashbox', 'branch_id' => $this->branches['A1'], ...$attributes,
        ]);
    }

    protected function assignTo(FinancialAccount $account, User $user, bool $isCustodian = false): mixed
    {
        return $this->act(AccountService::class, 'assign', $this->admin, $account, ['user_id' => $user->id, 'is_custodian' => $isCustodian]);
    }

    protected function opening(FinancialAccount $account, string|int|float $amount = 100, array $attributes = [], ?User $actor = null): FinancialTransaction
    {
        return $this->act(TransactionService::class, 'recordOpeningBalance', $actor ?? $this->admin, $account, [
            'amount' => $amount, 'transaction_date' => '2026-06-01', 'client_reference' => (string) Str::uuid(), ...$attributes,
        ]);
    }

    protected function postDraft(FinancialTransaction $transaction, ?User $actor = null, ?int $version = null): FinancialTransaction
    {
        return $this->act(TransactionService::class, 'post', $actor ?? $this->poster, $transaction, ['version' => $version ?? $this->fresh($transaction)->version]);
    }

    protected function balance(FinancialAccount $account): int
    {
        return $this->asTenant($this->tenantA, fn () => $account->balance());
    }

    protected function fresh(mixed $record): mixed
    {
        return $this->asTenant($this->tenantA, fn () => $record->fresh());
    }

    protected function category(string $direction): string
    {
        return $this->withDatabaseTenant($this->tenantA, function () use ($direction) {
            DB::table('financial_categories')->insertOrIgnore(['tenant_id' => $this->tenantA->id, 'code' => $direction, 'name' => 'n', 'direction' => $direction]);

            return DB::table('financial_categories')->where('code', $direction)->value('id');
        });
    }

    /** A draft written directly; income without a source, an expense without a destination, or a transfer. */
    protected function draft(?FinancialAccount $source, ?FinancialAccount $destination, string|int|float $amount, array $attributes = []): string
    {
        $type = match (true) {
            $source === null => 'income',
            $destination === null => 'expense',
            default => 'transfer',
        };
        $row = [
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantA->id, 'type' => $type, 'transaction_date' => '2026-06-10', 'amount' => $amount, 'currency' => 'EGP',
            'source_account_id' => $source?->id, 'destination_account_id' => $destination?->id, 'category_id' => $type === 'transfer' ? null : $this->category($type),
            'client_reference' => (string) Str::uuid(), 'recorded_by_user_id' => $this->admin->id, ...$attributes,
        ];
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_transactions')->insert($row));

        return $row['id'];
    }

    /** Input for income or an expense. */
    protected function entry(string $type, FinancialAccount $account, string|int|float $amount, array $attributes = []): array
    {
        return [
            'type' => $type, 'account_id' => $account->id, 'amount' => $amount, 'transaction_date' => '2026-06-10', 'category_id' => $this->category($type), 'method' => 'cash',
            ...($account->branch_id === null ? ['branch_id' => null] : []), 'client_reference' => (string) Str::uuid(), ...$attributes,
        ];
    }

    protected function transfer(FinancialAccount $source, FinancialAccount $destination, string|int|float $amount, array $attributes = []): array
    {
        return [
            'source_account_id' => $source->id, 'destination_account_id' => $destination->id, 'amount' => $amount, 'transaction_date' => '2026-06-10',
            'client_reference' => (string) Str::uuid(), ...$attributes,
        ];
    }

    protected function reversal(string $kind = 'correction', array $attributes = []): array
    {
        return ['kind' => $kind, 'reason' => 'Invented', 'client_reference' => (string) Str::uuid(), ...$attributes];
    }

    protected function recorded(string $type, FinancialAccount $account, string|int|float $amount, array $attributes = [], ?User $actor = null): FinancialTransaction
    {
        return $this->act(TransactionService::class, 'record', $actor ?? $this->admin, $this->entry($type, $account, $amount, $attributes));
    }

    protected function reversed(FinancialTransaction $original, string $kind = 'correction', array $attributes = [], ?User $actor = null): FinancialTransaction
    {
        return $this->act(ReversalService::class, 'reverse', $actor ?? $this->admin, $original, $this->reversal($kind, $attributes));
    }

    /** Posts without the application and its checks. */
    protected function postDirectly(string $id, ?User $by = null): void
    {
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame(1, DB::table('financial_transactions')->where('id', $id)->update([
            'status' => 'posted', 'transaction_number' => DB::table('financial_transactions')->max('transaction_number') + 1,
            'posted_by_user_id' => ($by ?? $this->poster)->id, 'posted_at' => now(),
        ])));
    }
}
