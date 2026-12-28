<?php

namespace Tests\Feature\Finance;

use App\Domain\Assistance\Services\DistributionService;
use App\Domain\Finance\Models\FinancialCategory;
use App\Domain\Finance\Services\CategoryService;
use App\Domain\Finance\Services\ClosingService;
use App\Domain\Finance\Services\SetupService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/** Beginning to pay deliveries from accounts, with deliveries that were made before. */
class SetupTest extends PaymentTestCase
{
    public function test_setup_leaves_earlier_deliveries_alone_and_closes_the_days_before(): void
    {
        $earlier = $this->deliver($this->request, [$this->money->id => 400], ['distributed_on' => '2026-06-17']);
        $before = $this->rows('assistance_distributions');

        $setup = $this->setUpFinance();
        $this->assertSame('2026-06-18', $setup->starts_on->toDateString());
        $this->assertSame([], $this->rows('financial_transactions'));
        $this->assertEquals($before, $this->rows('assistance_distributions'));
        $this->assertSame($earlier->id, $before[0]->id);
        $this->assertSame(['2026-06-17'], array_column($this->rows('financial_closings'), 'closed_through'));
        $this->assertSame(['financial_closing.closed', 'financial_setup.completed'], array_slice($this->loggedEvents(), -2));

        $this->assertInvalid('starts_on', fn () => $this->setUpFinance(['starts_on' => '2026-06-19']));
        $this->assertSame($setup->id, $this->act(SetupService::class, 'show', $this->admin)->id);
    }

    public function test_the_start_cannot_leave_money_out_or_count_it_twice(): void
    {
        $this->deliver($this->request, [$this->money->id => 100], ['distributed_on' => '2026-06-18']);
        $mistake = $this->deliver($this->request, [$this->money->id => 100], ['distributed_on' => '2026-06-19']);
        // Neither goods nor vouchers from before they had accounts are paid.
        $this->deliver($this->request, [$this->boxes->id => 1], ['distributed_on' => '2026-06-20']);
        $this->oldVoucher(100);
        // A later one needs a payment like all other money.
        $voucher = $this->deliver($this->request, [$this->money->id => 100], ['distributed_on' => '2026-06-19', 'delivery_method' => 'voucher']);

        foreach (['2026-06-18', '2026-06-19'] as $start) {
            $this->assertInvalid('starts_on', fn () => $this->setUpFinance(['starts_on' => $start]));
            $this->assertSqlState('23514', fn () => $this->setUpDirectly($start));
        }
        $this->act(DistributionService::class, 'reverse', $this->admin, $mistake, ['reason' => 'x']);
        $this->assertInvalid('starts_on', fn () => $this->setUpFinance(['starts_on' => '2026-06-19']));
        $this->assertSqlState('23514', fn () => $this->setUpDirectly('2026-06-19'));
        $this->act(DistributionService::class, 'reverse', $this->admin, $voucher, ['reason' => 'x']);

        $box = $this->account();
        $posted = $this->posted($box, 5, '2026-06-18');
        $this->assertInvalid('starts_on', fn () => $this->setUpFinance(['starts_on' => '2026-06-19']));
        $this->assertSqlState('23514', fn () => $this->setUpDirectly('2026-06-19'));

        // A correction on the same day leaves nothing behind; one dated after the start does.
        $reverse = ['destination_account_id' => null, 'source_account_id' => $box->id, 'branch_id' => $box->branch_id, 'reverses_transaction_id' => $posted, 'reversal_reason' => 'x'];
        foreach ([['correction', '2026-06-19']] as [$kind, $date]) {
            $this->undone(function () use ($box, $reverse, $kind, $date) {
                $this->posted($box, 5, $date, [...$reverse, 'reversal_kind' => $kind]);
                $this->assertInvalid('starts_on', fn () => $this->setUpFinance(['starts_on' => '2026-06-19']));
                $this->assertSqlState('23514', fn () => $this->setUpDirectly('2026-06-19'));
            });
        }
        $this->posted($box, 5, '2026-06-18', [...$reverse, 'reversal_kind' => 'correction']);
        $this->undone(fn () => $this->setUpDirectly('2026-06-19'));
        $this->assertSame('2026-06-19', $this->setUpFinance(['starts_on' => '2026-06-19'])->starts_on->toDateString());
    }

    public function test_the_input_is_checked(): void
    {
        $inactive = $this->category('expense', 'old');
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_categories')->where('id', $inactive)->update(['is_active' => false]));

        foreach ([['starts_on' => '2026-06-21'], ['starts_on' => null], ['starts_on' => '1900-01-02'],
            ['assistance_category_id' => $this->category('income')], ['assistance_category_id' => $inactive], ['refund_category_id' => $this->category('expense')], ['refund_category_id' => null]] as $values) {
            $this->assertInvalid(array_key_first($values), fn () => $this->setUpFinance($values));
        }

        $this->assertSqlState('23514', fn () => $this->setUpDirectly('2026-06-18', ['assistance_category_id' => $inactive]));
        $this->assertSqlState('23503', fn () => $this->setUpDirectly('2026-06-18', ['assistance_category_id' => $this->category('income')]));
        $this->assertSqlState('23503', fn () => $this->setUpDirectly('2026-06-18', ['refund_category_id' => $this->category('expense')]));
        // Not without closing the days before.
        $this->assertSqlState('23514', fn () => $this->setUpDirectly('2026-06-18', closed: null));
        $this->assertSqlState('23514', fn () => $this->setUpDirectly('2026-06-18', closed: '2026-06-16'));

        // The day is the organization's. At any moment, one of these two has another date than UTC.
        foreach (['Pacific/Kiritimati', 'Etc/GMT+12'] as $timezone) {
            $this->owner()->table('tenants')->where('id', $this->tenantA->id)->update(['timezone' => $timezone]);
            $today = new DateTimeImmutable('today', new DateTimeZone($timezone));
            $yesterday = $today->modify('-1 day')->format('Y-m-d');
            $this->undone(fn () => $this->setUpDirectly($today->format('Y-m-d'), closed: $yesterday));
            // The books cannot be closed through today, so this refuses for the date itself.
            $this->assertSqlState('23514', fn () => $this->setUpDirectly($today->modify('+1 day')->format('Y-m-d'), closed: $yesterday));
        }
    }

    public function test_a_start_more_than_a_year_ago_is_confirmed(): void
    {
        $this->travelTo('2026-06-20 12:00:00');
        foreach ([[], ['starts_on_confirmation' => true], ['starts_on_confirmation' => '2024-06-19']] as $confirmation) {
            $this->assertInvalid('starts_on_confirmation', fn () => $this->setUpFinance(['starts_on' => '2025-06-19', ...$confirmation]));
        }
        $this->assertSame([], $this->rows('financial_closings'));
        $this->undone(fn () => $this->setUpFinance(['starts_on' => '2025-06-20']));
        $this->assertSame('2025-06-19', $this->setUpFinance(['starts_on' => '2025-06-19', 'starts_on_confirmation' => '2025-06-19'])->starts_on->toDateString());
    }

    public function test_drafts_before_the_start_are_confirmed(): void
    {
        $box = $this->account();
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_transactions')->insert(['tenant_id' => $this->tenantA->id, 'type' => 'income', 'transaction_date' => '2026-06-17', 'amount' => 5, 'currency' => 'EGP',
            'destination_account_id' => $box->id, 'category_id' => $this->category('income'), 'client_reference' => fake()->uuid(), 'recorded_by_user_id' => $this->admin->id]));
        $this->assertInvalid('pending_drafts', fn () => $this->setUpFinance());
        $this->setUpFinance(['pending_drafts' => 1]);
    }

    public function test_the_days_before_the_start_stay_closed(): void
    {
        $close = fn (array $data) => $this->act(ClosingService::class, 'close', $this->admin, $data);
        $reopen = fn (?string $through) => $this->act(ClosingService::class, 'reopen', $this->admin, ['closed_through' => $through, 'reason' => 'x']);
        $directly = fn (?string $through) => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_closings')->insert(['tenant_id' => $this->tenantA->id, 'closed_through' => $through, 'reason' => 'x', 'closed_by_user_id' => $this->admin->id]));

        // Books that were closed further stay so.
        $close(['closed_through' => '2026-06-18']);
        $this->setUpFinance();
        $this->assertCount(1, $this->rows('financial_closings'));

        foreach (['2026-06-16', null] as $through) {
            $this->assertInvalid('closed_through', fn () => $reopen($through));
            $this->assertSqlState('23514', fn () => $directly($through));
        }
        $reopen('2026-06-17');
        $this->assertInvalid('closed_through', fn () => $reopen('2026-06-16'));
    }

    public function test_setup_is_permanent_and_keeps_its_categories(): void
    {
        $this->setUpFinance();
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame([], DB::table('information_schema.role_column_grants')
            ->where('table_name', 'financial_setups')->where('grantee', DB::getConfig('username'))->whereNotIn('privilege_type', ['SELECT', 'INSERT'])->pluck('column_name')->all()));
        $this->assertSqlState('23505', fn () => $this->setUpDirectly('2026-06-18', closed: null));

        foreach (['expense', 'income'] as $direction) {
            $category = $this->asTenant($this->tenantA, fn () => FinancialCategory::findOrFail($this->category($direction)));
            $this->assertInvalid('is_active', fn () => $this->act(CategoryService::class, 'update', $this->admin, $category, ['is_active' => false]));
            $this->assertSqlState('23514', fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_categories')->where('id', $category->id)->update(['is_active' => false])));
            $this->act(CategoryService::class, 'update', $this->admin, $category, ['name' => 'Renamed']);
        }
        $other = $this->asTenant($this->tenantA, fn () => FinancialCategory::findOrFail($this->category('expense', 'other')));
        $this->assertFalse($this->act(CategoryService::class, 'update', $this->admin, $other, ['is_active' => false])->is_active);
    }

    public function test_setup_cannot_be_lost_by_rolling_back(): void
    {
        $this->setUpFinance();
        $this->assertRollbackIsRefused('2026_12_31_000002_create_financial_setups.php');
    }

    /** Without the application and its checks. */
    private function setUpDirectly(string $start, array $attributes = [], ?string $closed = '2026-06-19'): void
    {
        $row = [...$this->setupInput(['starts_on' => $start]), 'tenant_id' => $this->tenantA->id, 'set_up_by_user_id' => $this->admin->id, ...$attributes];
        $this->withDatabaseTenant($this->tenantA, function () use ($row, $closed) {
            if ($closed !== null) {
                DB::table('financial_closings')->insert(['tenant_id' => $this->tenantA->id, 'closed_through' => $closed, 'reason' => 'x', 'closed_by_user_id' => $this->admin->id]);
            }
            DB::table('financial_setups')->insert($row);
        });
    }
}
