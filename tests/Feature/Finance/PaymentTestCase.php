<?php

namespace Tests\Feature\Finance;

use App\Domain\Assistance\Models\Allocation;
use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Assistance\Models\Distribution;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialSetup;
use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\SetupService;
use App\Domain\Tenancy\Models\Tenant;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Assistance\AssistanceTestCase;

/** An approved request of 1000 in money and 10 boxes, all allocated on 15 June. Today is 20 June. */
abstract class PaymentTestCase extends AssistanceTestCase
{
    protected AssistanceRequest $request;

    protected Allocation $money;

    protected Allocation $boxes;

    /** Inside undone(), everything runs in its transaction. */
    private bool $isNested = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->request = $this->approved();
        $this->money = $this->allocate($this->request, 1000);
        $this->boxes = $this->allocate($this->request, 10, 1);
        $this->travelTo('2026-06-20 12:00:00');
    }

    protected function category(string $direction, string $code = 'aid'): string
    {
        return $this->withDatabaseTenant($this->tenantA, function () use ($direction, $code) {
            DB::table('financial_categories')->insertOrIgnore(['tenant_id' => $this->tenantA->id, 'code' => "{$code}-{$direction}", 'name' => 'n', 'direction' => $direction]);

            return DB::table('financial_categories')->where('code', "{$code}-{$direction}")->value('id');
        });
    }

    protected function setupInput(array $attributes = []): array
    {
        return ['starts_on' => '2026-06-18', 'assistance_category_id' => $this->category('expense'), 'refund_category_id' => $this->category('income'), ...$attributes];
    }

    protected function setUpFinance(array $attributes = []): FinancialSetup
    {
        return $this->act(SetupService::class, 'setUp', $this->admin, $this->setupInput($attributes));
    }

    /** By default a cashbox of branch A1, holding the amount as posted income. */
    protected function account(string $code = 'BOX', int $holds = 0, array $attributes = []): FinancialAccount
    {
        $account = $this->act(AccountService::class, 'create', $this->admin, [
            'code' => $code, 'name' => "Account {$code}", 'type' => 'cashbox', 'branch_id' => $this->branches['A1'], ...$attributes,
        ]);

        if ($holds > 0) {
            $this->posted($account, $holds, '2026-06-18');
        }

        return $account;
    }

    /** Income written and posted directly. */
    protected function posted(FinancialAccount $account, int $amount, string $date, array $attributes = []): string
    {
        $id = $this->withDatabaseTenant($this->tenantA, function () use ($account, $amount, $date, $attributes) {
            $id = (string) Str::uuid();
            DB::table('financial_transactions')->insert([
                'id' => $id, 'tenant_id' => $this->tenantA->id, 'type' => 'income', 'transaction_date' => $date, 'amount' => $amount, 'currency' => 'EGP',
                'destination_account_id' => $account->id, 'category_id' => $this->category('income', 'other'), 'client_reference' => (string) Str::uuid(),
                'recorded_by_user_id' => $this->admin->id, ...$attributes,
            ]);

            return $id;
        });
        $isAllowed = ($attributes['reversal_kind'] ?? null) === 'correction' || $this->rows('financial_setups') !== [];
        $isAllowed ? $this->withDatabaseTenant($this->tenantA, fn () => $this->markPosted($id)) : $this->postAsBefore($id);

        return $id;
    }

    /** Posted before the rule that finance is set up first, by an earlier version. */
    protected function postAsBefore(string $id): void
    {
        $this->owner()->transaction(function ($owner) use ($id) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $owner->statement('alter table financial_transactions disable trigger financial_transactions_setup');
            $this->assertSame(1, $owner->table('financial_transactions')->where('id', $id)->update(['status' => 'posted', 'posted_by_user_id' => $this->checker->id,
                'posted_at' => now(), 'transaction_number' => $owner->table('financial_transactions')->max('transaction_number') + 1]));
            $owner->statement('alter table financial_transactions enable trigger financial_transactions_setup');
        });
    }

    protected function markPosted(string $id, ?string $by = null): int
    {
        return DB::table('financial_transactions')->where('id', $id)->update([
            'status' => 'posted', 'posted_by_user_id' => $by ?? $this->checker->id, 'posted_at' => now(),
            'transaction_number' => DB::table('financial_transactions')->max('transaction_number') + 1,
        ]);
    }

    /** A voucher for money as an earlier version saved it: marked as such, and without a payment. */
    protected function oldVoucher(int $amount, string $date = '2026-06-20'): Distribution
    {
        $id = (string) Str::uuid();
        $this->owner()->transaction(function ($owner) use ($id, $amount, $date) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $row = ['tenant_id' => $this->tenantA->id, 'assistance_request_id' => $this->request->id];
            $owner->table('assistance_distributions')->insert([...$row, 'id' => $id, 'kind' => 'money', 'distributed_on' => $date, 'delivery_method' => 'voucher', 'recipient_name' => 'Invented Neighbour',
                'recipient_relationship' => 'neighbour', 'acknowledgement' => 'signature', 'client_reference' => (string) Str::uuid(), 'recorded_by_user_id' => $this->admin->id, 'before_voucher_accounts' => true]);
            $owner->table('assistance_distribution_items')->insert([...$row, 'distribution_id' => $id, 'allocation_id' => $this->money->id, 'quantity' => $amount]);
        });

        return $this->asTenant($this->tenantA, fn () => Distribution::findOrFail($id));
    }

    /** @return list<object> */
    protected function rows(string $table): array
    {
        return $this->withDatabaseTenant($this->tenantA, fn () => DB::table($table)->orderBy('id')->get()->all());
    }

    /** Runs something and takes it back, so that what follows starts as before. */
    protected function undone(Closure $callback): void
    {
        $this->asTenant($this->tenantA, function () use ($callback) {
            DB::beginTransaction();
            $this->isNested = true;
            try {
                $callback();
            } finally {
                $this->isNested = false;
                DB::rollBack();
            }
        });
    }

    protected function asTenant(?Tenant $tenant, Closure $callback): mixed
    {
        return $this->isNested ? DB::transaction($callback) : parent::asTenant($tenant, $callback);
    }

    protected function withDatabaseTenant(?Tenant $tenant, Closure $callback): mixed
    {
        return $this->isNested ? DB::transaction($callback) : parent::withDatabaseTenant($tenant, $callback);
    }

    protected function assertRollbackIsRefused(string $migration): void
    {
        $migration = require database_path("migrations/{$migration}");
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_owner');
        try {
            $this->assertSqlState('23514', fn () => DB::transaction(fn () => $migration->down()));
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    protected function balance(FinancialAccount $account): int
    {
        return $this->asTenant($this->tenantA, fn () => $account->balance());
    }
}
