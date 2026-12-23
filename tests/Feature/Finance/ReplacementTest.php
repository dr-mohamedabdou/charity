<?php

namespace Tests\Feature\Finance;

use App\Domain\Assistance\Models\Distribution;
use App\Domain\Assistance\Models\DistributionItem;
use App\Domain\Assistance\Services\DistributionService;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\ClosingService;
use App\Domain\Finance\Services\ReversalService;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Recording a delivery from before the start of finance again, after a mistake. */
class ReplacementTest extends PaymentTestCase
{
    private User $reverser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reverser = $this->createUser($this->tenantA, 'reverser@a.test', ['assistance_distributions.record', 'assistance_distributions.reverse', 'financial_transactions.reverse', 'financial_accounts.oversee'], ['A1']);
    }

    public function test_a_wrong_amount_is_recorded_again_without_a_payment(): void
    {
        [$old, $box] = $this->start(300);
        $this->reverse($old, ['kind' => 'correction']);
        $before = $this->rows('assistance_distributions');

        $new = $this->again($old, 200);
        $this->assertSame(['2026-06-17', 'not_recorded', $old->id], [$new->distributed_on->toDateString(), $new->payment_status, $new->replaces_distribution_id]);
        $this->assertSame(100000, $this->balance($box));
        $this->assertEquals($before, array_values(array_filter($this->rows('assistance_distributions'), fn ($row) => $row->id !== $new->id)));
        $this->assertSame(['200.00', '0.00'], $this->deliveredAndReleased());
        $this->assertInvalid('replaces_distribution_id', fn () => $this->again($old, 100));

        // Replaced again, up to what was recorded at first.
        $this->reverse($new, ['kind' => 'correction']);
        $this->assertInvalid('items', fn () => $this->again($new, '300.01'));
        $this->again($new, 300);
        // The rest is paid as usual.
        $this->assertInvalid('items.0.quantity', fn () => $this->pay(701, $box));
        $this->assertSame('paid', $this->pay(700, $box)->payment_status);
        $this->assertSame(30000, $this->balance($box));
    }

    public function test_only_a_reversed_delivery_from_before_the_start_is_replaced(): void
    {
        $old = $this->deliverEarlier(300);
        $standing = $this->deliverEarlier(100);
        $this->act(DistributionService::class, 'reverse', $this->admin, $old, ['reason' => 'x']);
        // Before the setup it is simply recorded.
        $this->assertInvalid('replaces_distribution_id', fn () => $this->again($old, 100));
        $this->setUpFinance();
        $box = $this->account('BOX', 1000);
        $later = $this->pay(50, $box);
        $this->reverse($later, ['kind' => 'correction']);
        $second = $this->approved(['assistance_type_id' => $this->supportType('second', ['requires_eligibility' => false])->id]);
        $this->travelTo('2026-06-15 12:00:00');
        $allocation = $this->allocate($second, 1000);
        $this->travelTo('2026-06-20 12:00:00');
        $before = $this->everything();

        foreach ([$standing->id, $later->id, (string) Str::uuid()] as $id) {
            $this->assertInvalid('replaces_distribution_id', fn () => $this->again($id, 50));
        }
        // Not for another request, and not from another tenant.
        $this->assertInvalid('replaces_distribution_id', fn () => $this->act(DistributionService::class, 'deliver', $this->admin, $second,
            $this->delivery([$allocation->id => 50], ['distributed_on' => '2026-06-17', 'replaces_distribution_id' => $old->id])));
        $this->assertNull($this->asTenant($this->tenantB, fn () => Distribution::find($old->id)));
        $this->assertInvalid('distributed_on', fn () => $this->again($old, 50, ['distributed_on' => '2026-06-18']));
        $this->assertInvalid('distributed_on', fn () => $this->again($old, 50, ['distributed_on' => null]));
        $this->assertInvalid('items', fn () => $this->again($old, 301));
        $this->assertInvalid('account_id', fn () => $this->again($old, 50, ['account_id' => $box->id]));
        $this->assertInvalid('replaces_distribution_id', fn () => $this->deliver($this->request, [$this->boxes->id => 1], ['distributed_on' => '2026-06-17', 'replaces_distribution_id' => $old->id]));
        // Without naming it, those days stay closed.
        $this->assertInvalid('distributed_on', fn () => $this->again($old, 50, ['replaces_distribution_id' => null, 'account_id' => $box->id, 'delivery_method' => 'cash']));
        $this->assertEquals($before, $this->everything());
    }

    public function test_a_refund_that_did_not_happen_is_corrected_with_the_replacement(): void
    {
        [$old, $box] = $this->start(300);
        $this->refund($old, $box);
        $this->assertSame([130000, 30000], [$this->balance($box), $this->refundIncome()]);
        $before = $this->rows('financial_transactions');
        $refund = $this->incomeOf($old);
        // Not on its own.
        $this->assertInvalid('status', fn () => $this->act(ReversalService::class, 'reverse', $this->admin, $refund, ['kind' => 'correction', 'reason' => 'x', 'client_reference' => (string) Str::uuid()]));

        $new = $this->again($old, 300);
        $this->assertSame([100000, 0], [$this->balance($box), $this->refundIncome()]);
        $this->assertSame(['not_recorded', 'not_recorded'], [$new->payment_status, $this->fresh($old)->payment_status]);
        $after = $this->rows('financial_transactions');
        $added = array_values(array_filter($after, fn ($row) => ! in_array($row, $before, false)));
        $this->assertCount(count($before) + 1, $after);
        $this->assertCount(1, $added);
        $this->assertEquals([$refund->id, 'income', 'correction', '300.00', '2026-06-19', $box->id, null, $this->admin->id, $this->admin->id, $old->id],
            [$added[0]->reverses_transaction_id, $added[0]->type, $added[0]->reversal_kind, $added[0]->amount, $added[0]->transaction_date, $added[0]->source_account_id,
                $added[0]->destination_account_id, $added[0]->recorded_by_user_id, $added[0]->posted_by_user_id, $added[0]->assistance_distribution_id]);
        $this->assertSame(['financial_transaction.posted', 'assistance_distribution.recorded'], array_slice($this->loggedEvents(), -2));

        // Once only, also after the replacement was itself a mistake.
        $before = $this->everything();
        $this->assertInvalid('replaces_distribution_id', fn () => $this->again($old, 300));
        $this->assertEquals($before, $this->everything());
        $this->reverse($new, ['kind' => 'correction']);
        $this->again($new, 300);
        $this->assertSame([100000, 0], [$this->balance($box), $this->refundIncome()]);
    }

    public function test_part_of_the_money_really_came_back(): void
    {
        [$old, $box] = $this->start(300);
        $this->refund($old, $box);
        $this->again($old, 200);
        $this->posted($box, 100, '2026-06-19');
        $this->assertSame(110000, $this->balance($box));
    }

    public function test_the_correction_is_dated_on_an_open_day(): void
    {
        [$old, $box] = $this->start(300);
        $this->refund($old, $box, '2026-06-18');
        $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-18']);
        $this->again($old, 300);
        $this->assertSame('2026-06-19', $this->asTenant($this->tenantA, fn () => $this->incomeOf($old, false)->reversal()->first()->transaction_date->toDateString()));
        $this->assertSame(100000, $this->balance($box));
    }

    public function test_correcting_a_refund_needs_the_rights_and_someone_else(): void
    {
        [$old, $box] = $this->start(300);
        $this->refund($old, $box);
        $before = $this->everything();
        $rights = ['assistance_distributions.record', 'financial_transactions.reverse'];
        $user = fn (string $name, array $permissions, array $branches = ['A1']) => $this->createUser($this->tenantA, "{$name}@a.test", $permissions, $branches);
        $this->asTenant($this->tenantA, fn () => $this->attachRole($this->director, $this->createRole('extra', [...$rights, 'financial_accounts.oversee'])));

        foreach ([
            'recorded the refund' => $this->reverser,
            'gave the final approval' => $this->director,
            'may not reverse' => $user('u1', [$rights[0], 'financial_transactions.record_expense', 'financial_accounts.oversee']),
            'may not deliver' => $user('u2', [$rights[1], 'financial_accounts.oversee']),
            'has no access to the account' => $user('u3', $rights),
            'is of another branch' => $user('u4', [...$rights, 'financial_accounts.oversee'], ['A2']),
        ] as $actor) {
            $this->assertForbidden(fn () => $this->again($old, 300, [], $actor));
        }
        $this->assertEquals($before, $this->everything());
        // No other right is needed.
        $this->again($old, 300, [], $user('u5', [...$rights, 'financial_accounts.oversee']));
        $this->assertSame(100000, $this->balance($box));
    }

    public function test_money_that_was_spent_or_an_ended_account_prevents_it_as_a_whole(): void
    {
        [$old, $box] = $this->start(300);
        $empty = $this->account('EMPTY');
        $this->refund($old, $empty);
        $this->pay(200, $empty);
        $before = $this->everything();
        $this->assertInvalid('amount', fn () => $this->again($old, 300));
        $this->assertEquals($before, $this->everything());

        $this->pay(100, $empty);
        $this->act(AccountService::class, 'deactivate', $this->admin, $empty, ['reason' => 'x']);
        $before = $this->everything();
        $this->assertInvalid('account', fn () => $this->again($old, 300));
        $this->assertEquals($before, $this->everything());
        $this->assertSame(100000, $this->balance($box));
    }

    /** @return array<string, array{class-string, string}> */
    public static function savingSteps(): array
    {
        return [
            'the delivery is saved' => [Distribution::class, 'created'],
            'its items are saved' => [DistributionItem::class, 'created'],
            'the correction is saved' => [FinancialTransaction::class, 'created'],
            'the correction is posted' => [FinancialTransaction::class, 'updated'],
        ];
    }

    #[DataProvider('savingSteps')]
    public function test_a_failure_leaves_neither_a_replacement_nor_a_correction(string $model, string $event): void
    {
        [$old, $box] = $this->start(300);
        $this->refund($old, $box);
        $before = $this->everything();
        $fails = true;
        $model::$event(function () use (&$fails) {
            throw_if($fails, RuntimeException::class, 'Invented failure');
        });

        try {
            $this->again($old, 300);
            $this->fail('Nothing failed.');
        } catch (RuntimeException $e) {
            $this->assertSame('Invented failure', $e->getMessage());
        }
        $this->assertEquals($before, $this->everything());
        $fails = false;
        $this->again($old, 300);
        $this->assertSame(100000, $this->balance($box));
    }

    public function test_money_that_was_back_before_the_start_is_not_counted_again(): void
    {
        [$old, $box] = $this->start(300);
        $this->assertInvalid('returned_on', fn () => $this->reverse($old, ['kind' => 'refund', 'returned_on' => '2026-06-16']));
        $this->assertInvalid('account_id', fn () => $this->reverse($old, ['kind' => 'refund', 'returned_on' => '2026-06-17', 'account_id' => $box->id]));
        $this->assertInvalid('account_id', fn () => $this->reverse($old, ['kind' => 'refund', 'returned_on' => '2026-06-18']));
        $transactions = $this->rows('financial_transactions');
        $back = $this->reverse($old, ['kind' => 'refund', 'returned_on' => '2026-06-17']);
        $this->assertSame(['2026-06-17', 'refund', 'not_recorded'], [$back->returned_on->toDateString(), $back->reversal_kind, $back->payment_status]);

        // There is no income to correct, so this needs no financial right.
        $this->again($old, 300, [], $this->createUser($this->tenantA, 'u@a.test', ['assistance_distributions.record'], ['A1']));
        $this->assertEquals($transactions, $this->rows('financial_transactions'));
        $this->assertSame(100000, $this->balance($box));
    }

    public function test_it_works_over_http(): void
    {
        [$old, $box] = $this->start(300);
        $this->send($this->reverser, 'POST', "/assistance-distributions/{$old->id}/reverse", ['kind' => 'refund', 'returned_on' => '2026-06-19', 'account_id' => $box->id, 'reason' => 'x'])
            ->assertOk()->assertJson(['returned_on' => '2026-06-19', 'payment_status' => 'returned']);
        $input = $this->delivery([$this->money->id => 300], ['distributed_on' => '2026-06-17', 'replaces_distribution_id' => $old->id]);
        $url = "/assistance-requests/{$this->request->id}/distributions";
        $this->send($this->reverser, 'POST', $url, $input)->assertForbidden();
        $this->send($this->admin, 'POST', $url, $input)->assertCreated()->assertJson(['payment_status' => 'not_recorded', 'replaces_distribution_id' => $old->id]);
        $this->assertSame(['not_recorded', 'not_recorded'], array_column($this->send($this->admin, 'GET', $url)->assertOk()->json(), 'payment_status'));
    }

    /** A delivery made on the 17th, a start on the 18th, and an account that holds 1000. @return array{Distribution, FinancialAccount} */
    private function start(int $amount): array
    {
        $old = $this->deliverEarlier($amount);
        $this->setUpFinance();

        return [$old, $this->account('BOX', 1000)];
    }

    private function deliverEarlier(int $amount): Distribution
    {
        return $this->deliver($this->request, [$this->money->id => $amount], ['distributed_on' => '2026-06-17']);
    }

    private function again(Distribution|string $replaced, string|int $amount, array $attributes = [], ?User $actor = null): Distribution
    {
        return $this->act(DistributionService::class, 'deliver', $actor ?? $this->admin, $this->request, $this->delivery([$this->money->id => $amount],
            ['distributed_on' => '2026-06-17', 'replaces_distribution_id' => is_string($replaced) ? $replaced : $replaced->id, ...$attributes]));
    }

    private function pay(int $amount, FinancialAccount $account): Distribution
    {
        return $this->deliver($this->request, [$this->money->id => $amount], ['delivery_method' => 'cash', 'account_id' => $account->id]);
    }

    private function reverse(Distribution $distribution, array $attributes): Distribution
    {
        return $this->act(DistributionService::class, 'reverse', $this->reverser, $distribution, ['reason' => 'x', ...$attributes]);
    }

    private function refund(Distribution $distribution, FinancialAccount $account, string $date = '2026-06-19'): void
    {
        $this->reverse($distribution, ['kind' => 'refund', 'returned_on' => $date, 'account_id' => $account->id]);
    }

    private function incomeOf(Distribution $distribution, bool $nested = true): FinancialTransaction
    {
        $find = fn () => FinancialTransaction::where('assistance_distribution_id', $distribution->id)->whereNull('reverses_transaction_id')->firstOrFail();

        return $nested ? $this->asTenant($this->tenantA, $find) : $find();
    }

    /** Income of the category for returned money less its corrections, in hundredths. */
    private function refundIncome(): int
    {
        return (int) $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_transactions')->where('status', 'posted')->where('category_id', $this->category('income'))
            ->sum(DB::raw('case when destination_account_id is null then -amount else amount end * 100')));
    }

    /** @return list<string> */
    private function deliveredAndReleased(): array
    {
        $allocation = $this->fresh($this->money);

        return [$allocation->delivered_quantity, $allocation->released_quantity];
    }

    private function everything(): array
    {
        return array_map($this->rows(...), ['assistance_requests', 'assistance_allocations', 'assistance_distributions', 'assistance_distribution_items', 'financial_transactions']);
    }
}
