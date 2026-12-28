<?php

namespace Tests\Feature\Finance;

use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Assistance\Models\Distribution;
use App\Domain\Assistance\Models\DistributionItem;
use App\Domain\Assistance\Services\DistributionService;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\ClosingService;
use App\Domain\Finance\Services\ReversalService;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Deliveries of money and their payments, through the application. */
class AssistancePaymentTest extends PaymentTestCase
{
    private User $reverser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reverser = $this->createUser($this->tenantA, 'reverser@a.test', ['assistance_distributions.reverse', 'financial_transactions.reverse', 'financial_accounts.oversee'], ['A1']);
    }

    public function test_parts_are_paid_from_different_accounts_until_all_is_delivered(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 500);
        $bank = $this->account('BANK', 700, ['type' => 'bank', 'branch_id' => null]);

        $first = $this->pay(400, ['account_id' => $box->id, 'distributed_on' => '2026-06-19']);
        $this->assertSame('paid', $first->payment_status);
        $this->pay(500, ['account_id' => $bank->id, 'delivery_method' => 'cheque', 'payment_reference' => '0001']);
        $this->assertSame([10000, 20000], [$this->balance($box), $this->balance($bank)]);
        $this->assertSame('approved', $this->statusOf($this->request));
        $this->pay(100, ['account_id' => $bank->id, 'delivery_method' => 'other']);
        $this->deliver($this->request, [$this->boxes->id => 10]);
        $this->assertSame('completed', $this->statusOf($this->request));

        $payment = $this->paymentOf($first);
        $this->assertEquals(['type' => 'expense', 'status' => 'posted', 'amount' => '400.00', 'transaction_date' => '2026-06-19', 'method' => 'cash', 'source_account_id' => $box->id,
            'branch_id' => $this->branches['A1'], 'category_id' => $this->category('expense'), 'recorded_by_user_id' => $this->admin->id, 'posted_by_user_id' => $this->admin->id, 'description' => null, 'reference' => null],
            array_intersect_key($payment->toArray(), array_flip(['type', 'status', 'amount', 'transaction_date', 'method', 'source_account_id', 'branch_id', 'category_id', 'recorded_by_user_id', 'posted_by_user_id', 'description', 'reference'])));
        // Goods have none.
        $this->assertCount(3, array_filter($this->rows('financial_transactions'), fn ($row) => $row->assistance_distribution_id !== null));
    }

    public function test_one_delivery_of_two_allocations_has_one_payment(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 1000);
        $request = $this->approved(['assistance_type_id' => $this->supportType('second', ['requires_eligibility' => false])->id]);
        [$one, $two] = [$this->allocate($request, '100.10'), $this->allocate($request, '200.20')];
        $delivery = $this->deliver($request, [$one->id => '100.10', $two->id => '200.20'], ['delivery_method' => 'cash', 'account_id' => $box->id]);
        $this->assertSame('300.30', $this->paymentOf($delivery)->amount);
        $this->assertSame(69970, $this->balance($box));
    }

    public function test_goods_are_not_paid(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 1000);
        foreach (['collection', 'voucher'] as $method) {
            $this->assertInvalid('account_id', fn () => $this->deliver($this->request, [$this->boxes->id => 1], ['delivery_method' => $method, 'account_id' => $box->id]));
            $this->assertSame('no_payment', $this->deliver($this->request, [$this->boxes->id => 1], ['delivery_method' => $method])->payment_status);
        }
        $this->assertSame(100000, $this->balance($box));
    }

    public function test_vouchers_for_money_need_the_right_to_spend_in_the_branch(): void
    {
        $user = fn (string $name, array $permissions, array $branches = ['A1']) => $this->createUser($this->tenantA, "{$name}@a.test", $permissions, $branches);
        $deliverer = $user('deliverer', ['assistance_distributions.record']);
        $voucher = ['delivery_method' => 'voucher'];
        $early = $this->pay(1, [...$voucher, 'distributed_on' => '2026-06-17'], $deliverer);
        $this->setUpFinance();
        $paid = [...$voucher, 'account_id' => $this->account('VOUCHERS', 10, ['type' => 'voucher'])->id];
        $both = ['assistance_distributions.record', 'financial_transactions.record_expense'];
        $near = $user('near', $both);
        $this->assertForbidden(fn () => $this->pay(1, $paid, $deliverer));
        $this->assertForbidden(fn () => $this->pay(1, $paid, $user('far', $both, ['A2'])));
        $this->assertForbidden(fn () => $this->pay(1, $paid, $near));
        $this->assignTo($paid['account_id'], $near);
        $this->assertSame('paid', $this->pay(1, $paid, $near)->payment_status);
        // Also for one from before the start that is recorded again, although nothing is paid for it.
        $this->reverse($early, ['kind' => 'correction']);
        $again = [...$voucher, 'distributed_on' => '2026-06-17', 'replaces_distribution_id' => $early->id];
        $this->assertForbidden(fn () => $this->pay(1, $again, $deliverer));
        $this->assertSame('not_recorded', $this->pay(1, $again, $near)->payment_status);
        $goods = $this->act(DistributionService::class, 'deliver', $deliverer, $this->request, $this->delivery([$this->boxes->id => 1], $voucher));
        $this->assertSame('no_payment', $goods->payment_status);
    }

    /** The bank says 1000 at the start, but a cheque of 100 from before it has not been cashed. */
    public function test_cheques_that_were_not_cashed_at_the_start(): void
    {
        $cheque = ['delivery_method' => 'cheque', 'payment_reference' => '0001'];
        foreach ([null, ' '] as $number) {
            $this->assertInvalid('payment_reference', fn () => $this->pay(100, [...$cheque, 'payment_reference' => $number]));
        }
        [$cashed, $bounced] = [$this->pay(100, [...$cheque, 'distributed_on' => '2026-06-17']), $this->pay(100, [...$cheque, 'distributed_on' => '2026-06-17'])];
        $this->setUpFinance();
        $bank = $this->account('BANK', 0, ['type' => 'bank']);
        $poster = $this->createUser($this->tenantA, 'poster@a.test', ['financial_transactions.post', 'financial_accounts.oversee'], ['A1']);
        // By the rule: what was there when the day began, less both cheques.
        $opening = $this->act(TransactionService::class, 'recordOpeningBalance', $this->admin, $bank, ['amount' => 800, 'transaction_date' => '2026-06-18', 'client_reference' => (string) Str::uuid()]);
        $this->act(TransactionService::class, 'post', $poster, $opening, ['version' => 1]);
        $later = $this->pay(50, [...$cheque, 'account_id' => $bank->id, 'distributed_on' => '2026-06-18']);
        // The bank now has 1000 - 100 - 50.
        $this->reverse($bounced, ['kind' => 'refund', 'returned_on' => '2026-06-20', 'account_id' => $bank->id]);
        $this->assertSame(85000, $this->balance($bank));
        $this->reverse($later, ['kind' => 'refund', 'returned_on' => '2026-06-20']);
        $this->assertSame(90000, $this->balance($bank));
        $this->assertSame('not_recorded', $this->fresh($cashed)->payment_status);
    }

    public function test_without_setup_nothing_changes(): void
    {
        $box = $this->account('BOX', 1000);
        $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-18']);
        $this->assertInvalid('account_id', fn () => $this->pay(5, ['account_id' => $box->id]));
        $delivery = $this->pay(5, ['distributed_on' => '2026-06-17']);
        $this->assertSame('not_recorded', $delivery->payment_status);
        $reversed = $this->reverse($delivery, [], $this->admin);
        $this->assertNull($reversed->reversal_kind);
        $this->assertSame(100000, $this->balance($box));
    }

    public function test_a_payment_needs_a_suitable_account_and_an_open_day(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 100);
        $bank = $this->account('BANK', 100, ['type' => 'bank']);
        $wallet = $this->account('WALLET', 100, ['type' => 'e_wallet']);
        $vouchers = $this->account('VOUCHERS', 100, ['type' => 'voucher']);
        $foreign = $this->account('FAR', 100, ['branch_id' => $this->branches['A2']]);
        $ended = $this->account('ENDED');
        $this->act(AccountService::class, 'deactivate', $this->admin, $ended, ['reason' => 'x']);
        $before = $this->everything();

        foreach ([[null, 'cash'], [$foreign, 'cash'], [$ended, 'cash'], [$bank, 'cash'], [$wallet, 'cash'], [$box, 'bank_transfer'], [$box, 'other'], [$bank, 'e_wallet'], [$wallet, 'cheque'],
            [null, 'voucher'], [$box, 'voucher'], [$bank, 'voucher'], [$vouchers, 'cash'], [$vouchers, 'other']] as [$account, $method]) {
            $this->assertInvalid('account_id', fn () => $this->pay(5, ['account_id' => $account?->id, 'delivery_method' => $method, 'payment_reference' => '0001']));
        }
        $this->assertInvalid('amount', fn () => $this->pay('100.01', ['account_id' => $box->id]));
        $this->assertInvalid('account', fn () => $this->pay(5, ['account_id' => (string) Str::uuid()]));
        // Before the start.
        $this->assertInvalid('distributed_on', fn () => $this->pay(5, ['account_id' => $box->id, 'distributed_on' => '2026-06-17']));
        $this->assertInvalid('distributed_on', fn () => $this->pay(5, ['account_id' => $vouchers->id, 'delivery_method' => 'voucher', 'distributed_on' => '2026-06-17']));
        $this->assertEquals($before, $this->everything());

        // Goods do not depend on the books.
        $this->deliver($this->request, [$this->boxes->id => 1], ['distributed_on' => '2026-06-17']);
        $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-19']);
        $this->assertInvalid('distributed_on', fn () => $this->pay(5, ['account_id' => $box->id, 'distributed_on' => '2026-06-19']));
        $this->pay(100, ['account_id' => $box->id]);
        $this->pay(100, ['account_id' => $wallet->id, 'delivery_method' => 'e_wallet']);
        $this->assertSame([0, 0], [$this->balance($box), $this->balance($wallet)]);
    }

    public function test_paying_needs_both_rights_and_the_account(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 100);
        $user = fn (string $name, array $permissions, array $branches = ['A1']) => $this->createUser($this->tenantA, "{$name}@a.test", $permissions, $branches);
        $both = ['assistance_distributions.record', 'financial_transactions.record_expense'];
        $assigned = $user('assigned', $both);
        $this->assignTo($box->id, $assigned);
        foreach ([$user('unassigned', $both), $user('payer', ['financial_transactions.record_expense', 'financial_accounts.oversee']), $user('deliverer', ['assistance_distributions.record', 'financial_accounts.oversee']),
            $user('far', [...$both, 'financial_accounts.oversee'], ['A2'])] as $actor) {
            $this->assertForbidden(fn () => $this->pay(5, ['account_id' => $box->id], $actor));
        }
        $delivery = $this->pay(5, ['account_id' => $box->id], $assigned);

        // Whoever gave the final approval cannot, with all the rights.
        $this->grant($this->director, [...$both, 'financial_accounts.oversee']);
        $this->assertForbidden(fn () => $this->pay(5, ['account_id' => $box->id], $this->director));

        // The same for taking it back, and never by the person who recorded it.
        $back = ['assistance_distributions.reverse', 'financial_transactions.reverse'];
        $this->grant($assigned, $back);
        foreach ([$assigned, $user('back1', $back), $user('back2', [$back[0], 'financial_accounts.oversee']), $user('back3', [$back[1], 'financial_accounts.oversee'])] as $actor) {
            $this->assertForbidden(fn () => $this->reverse($delivery, ['kind' => 'correction'], $actor));
        }
        $this->reverse($delivery, ['kind' => 'correction']);
        $this->assertSame(10000, $this->balance($box));
    }

    public function test_a_correction_goes_back_to_the_account_on_the_day_of_the_delivery(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 1000);
        $delivery = $this->pay(1000, ['account_id' => $box->id, 'distributed_on' => '2026-06-18']);
        $second = null;
        foreach ([['kind' => null], ['kind' => 'x'], ['kind' => 'correction', 'returned_on' => '2026-06-20'], ['kind' => 'correction', 'account_id' => $box->id]] as $input) {
            $this->assertInvalid(array_key_last($input), fn () => $this->reverse($delivery, $input));
        }

        $reversed = $this->reverse($delivery, ['kind' => 'correction', 'reason' => 'Secret reason']);
        $this->assertSame(['returned', 'correction'], [$reversed->payment_status, $reversed->reversal_kind]);
        $this->assertSame(100000, $this->balance($box));
        $this->assertSame('approved', $this->statusOf($this->request));
        $back = $this->asTenant($this->tenantA, fn () => $this->paymentOf($delivery, false)->reversal()->first());
        $this->assertSame(['2026-06-18', 'correction', $this->reverser->id, $this->reverser->id], [$back->transaction_date->toDateString(), $back->reversal_kind->value, $back->recorded_by_user_id, $back->posted_by_user_id]);
        $this->assertStringNotContainsString('Secret', json_encode($this->rows('financial_transactions')));
        $this->assertInvalid('reversed_at', fn () => $this->reverse($delivery, ['kind' => 'correction']));

        // The right one can be recorded now. Once its day is closed, a correction is dated on the first open day.
        $second = $this->pay(900, ['account_id' => $box->id, 'distributed_on' => '2026-06-18']);
        $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-18']);
        $this->reverse($second, ['kind' => 'correction']);
        $dates = array_column(array_filter($this->rows('financial_transactions'), fn ($row) => $row->reversal_kind !== null), 'transaction_date');
        $this->assertEqualsCanonicalizing(['2026-06-18', '2026-06-19'], $dates);
    }

    public function test_money_that_came_back_can_go_to_another_account_on_its_own_day(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 1000);
        $bank = $this->account('BANK', 0, ['type' => 'bank']);
        $foreign = $this->account('FAR', 0, ['branch_id' => $this->branches['A2']]);
        $delivery = $this->pay(1000, ['account_id' => $box->id, 'distributed_on' => '2026-06-19']);

        foreach ([['returned_on', null, []], ['returned_on', '2026-06-18', []], ['returned_on', '2026-06-21', []], ['account_id', '2026-06-20', ['account_id' => $foreign->id]]] as [$field, $date, $extra]) {
            $this->assertInvalid($field, fn () => $this->reverse($delivery, ['kind' => 'refund', 'returned_on' => $date, ...$extra], $this->overseer()));
        }
        $this->reverse($delivery, ['kind' => 'refund', 'returned_on' => '2026-06-20', 'account_id' => $bank->id]);
        $this->assertSame([0, 100000], [$this->balance($box), $this->balance($bank)]);

        // Part of it was kept after all.
        $kept = $this->pay(300, ['account_id' => $bank->id, 'delivery_method' => 'bank_transfer']);
        $this->assertSame(70000, $this->balance($bank));
        $this->reverse($kept, ['kind' => 'refund', 'returned_on' => '2026-06-20']);
        $this->assertSame(100000, $this->balance($bank));
    }

    public function test_deliveries_made_before_the_start(): void
    {
        [$wrong, $returned] = [$this->deliver($this->request, [$this->money->id => 300], ['distributed_on' => '2026-06-16', 'delivery_method' => 'cash']), $this->deliver($this->request, [$this->money->id => 200], ['distributed_on' => '2026-06-17'])];
        $this->setUpFinance();
        $box = $this->account('BOX', 100);
        $this->assertSame('not_recorded', $this->fresh($wrong)->payment_status);

        // Never paid by the organization's accounts here, so a mistake moves no money.
        $this->assertSame('not_recorded', $this->reverse($wrong, ['kind' => 'correction'])->payment_status);
        $this->assertSame(10000, $this->balance($box));

        $this->assertInvalid('account_id', fn () => $this->reverse($returned, ['kind' => 'refund', 'returned_on' => '2026-06-19']));
        $this->assertInvalid('returned_on', fn () => $this->reverse($returned, ['kind' => 'refund', 'returned_on' => '2026-06-16']));
        $this->assertSame('returned', $this->reverse($returned, ['kind' => 'refund', 'returned_on' => '2026-06-19', 'account_id' => $box->id])->payment_status);
        $this->assertSame(30000, $this->balance($box));
        $income = $this->paymentOf($returned);
        $this->assertSame(['income', $this->category('income')], [$income->type->value, $income->category_id]);
        $this->assertInvalid('status', fn () => $this->act(ReversalService::class, 'reverse', $this->admin, $income, ['kind' => 'correction', 'reason' => 'x', 'client_reference' => (string) Str::uuid()]));
    }

    public function test_reversing_a_voucher_from_before_they_had_accounts_moves_no_money(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 100);
        $voucher = $this->oldVoucher(5);
        $this->assertSame('no_payment', $voucher->payment_status);
        $this->assertInvalid('returned_on', fn () => $this->reverse($voucher, ['kind' => 'refund', 'returned_on' => '2026-06-20']));
        $this->assertForbidden(fn () => $this->reverse($voucher, ['kind' => 'refund'], $this->admin));
        $this->assertInvalid('account_id', fn () => $this->reverse($voucher, ['kind' => 'refund', 'account_id' => $box->id]));
        $this->assertSame('no_payment', $this->reverse($voucher, ['kind' => 'refund'])->payment_status);
        // Goods are reversed as before, also by whoever recorded them.
        $goods = $this->deliver($this->request, [$this->boxes->id => 1]);
        $this->assertNull($this->reverse($goods, [], $this->admin)->reversal_kind);
        $this->assertSame(10000, $this->balance($box));
    }

    public function test_a_payment_is_not_changed_on_its_own(): void
    {
        $this->setUpFinance();
        $payment = $this->paymentOf($this->pay(5, ['account_id' => $this->account('BOX', 100)->id]));
        $this->assertInvalid('status', fn () => $this->act(ReversalService::class, 'reverse', $this->admin, $payment, ['kind' => 'correction', 'reason' => 'x', 'client_reference' => (string) Str::uuid()]));
        $this->assertInvalid('status', fn () => $this->act(TransactionService::class, 'cancel', $this->admin, $payment));
        $this->assertInvalid('status', fn () => $this->act(TransactionService::class, 'update', $this->admin, $payment, []));
    }

    public function test_the_same_delivery_sent_twice_is_paid_once(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 100);
        $input = ['account_id' => $box->id, 'client_reference' => (string) Str::uuid()];
        $this->pay(5, $input);
        $before = $this->everything();
        $this->assertInvalid('client_reference', fn () => $this->pay(5, $input));
        $this->assertEquals($before, $this->everything());
        $this->assertSame(9500, $this->balance($box));
    }

    /** @return array<string, array{class-string, string}> */
    public static function savingSteps(): array
    {
        return [
            'the delivery is saved' => [Distribution::class, 'created'],
            'its items are saved' => [DistributionItem::class, 'created'],
            'the payment is saved' => [FinancialTransaction::class, 'created'],
            'the payment is posted' => [FinancialTransaction::class, 'updated'],
            'the request is completed' => [AssistanceRequest::class, 'updated'],
        ];
    }

    #[DataProvider('savingSteps')]
    public function test_a_failure_leaves_neither_a_delivery_nor_a_payment(string $model, string $event): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 1000);
        $this->deliver($this->request, [$this->boxes->id => 10]);
        $before = $this->everything();
        $fails = true;
        $model::$event(function () use (&$fails) {
            throw_if($fails, RuntimeException::class, 'Invented failure');
        });

        $this->assertFails(fn () => $this->pay(1000, ['account_id' => $box->id]));
        $this->assertEquals($before, $this->everything());
        $fails = false;
        $delivery = $this->pay(1000, ['account_id' => $box->id]);
        $this->assertSame('completed', $this->statusOf($this->request));

        if ($model === DistributionItem::class) {
            return;
        }

        // The same when it is taken back.
        $before = $this->everything();
        $fails = true;
        Distribution::updated(function () use (&$fails) {
            throw_if($fails, RuntimeException::class, 'Invented failure');
        });
        $this->assertFails(fn () => $this->reverse($delivery, ['kind' => 'correction']));
        $this->assertEquals($before, $this->everything());
        $fails = false;
        $this->reverse($delivery, ['kind' => 'correction']);
        $this->assertSame(100000, $this->balance($box));
    }

    public function test_each_side_sees_only_what_it_needs(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 777);
        $worker = $this->createUser($this->tenantA, 'worker@a.test', ['assistance_requests.view', 'assistance_distributions.view'], ['A1']);
        $accountant = $this->createUser($this->tenantA, 'accountant@a.test', ['financial_transactions.view', 'financial_transactions.view_sensitive', 'financial_accounts.oversee'], ['A1']);
        $url = "/assistance-requests/{$this->request->id}/distributions";
        $delivery = $this->send($this->admin, 'POST', $url, $this->delivery([$this->money->id => 5], ['delivery_method' => 'cash', 'account_id' => $box->id, 'notes' => 'Secret note']))
            ->assertCreated()->assertJson(['payment_status' => 'paid'])->json('id');
        $this->send($this->reverser, 'POST', "/assistance-distributions/{$delivery}/reverse", ['kind' => 'refund', 'returned_on' => '2026-06-20', 'reason' => 'Secret reason'])->assertOk()->assertJson(['payment_status' => 'returned']);

        $seen = $this->send($worker, 'GET', $url)->assertOk()->assertJsonPath('0.payment_status', 'returned')->getContent();
        foreach ([$box->id, 'BOX', 'payment"', 'account'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $seen);
        }
        $this->assertStringNotContainsString('777', $this->withoutIdsAndTimes($seen));
        $this->send($worker, 'GET', '/financial-transactions')->assertForbidden();

        $list = $this->send($accountant, 'GET', '/financial-transactions?type=expense')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.assistance_request_number', $this->fresh($this->request)->request_number);
        foreach (['Secret', 'Neighbour', $delivery, $this->request->id, $this->family->id] as $hidden) {
            $this->assertStringNotContainsString($hidden, $list->getContent());
        }
        $this->send($accountant, 'GET', $url)->assertForbidden();
        $this->assertStringNotContainsString('Secret', json_encode($this->securityLog->getRecords()));
    }

    public function test_after_a_move_the_new_branch_pays_and_the_old_payment_stays(): void
    {
        $this->setUpFinance();
        [$old, $new] = [$this->account('OLD', 100), $this->account('NEW', 100, ['branch_id' => $this->branches['A2']])];
        $before = $this->pay(5, ['account_id' => $old->id]);
        $this->owner()->transaction(function ($owner) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $owner->table('families')->where('id', $this->family->id)->update(['branch_id' => $this->branches['A2']]);
        });
        $this->assertInvalid('account_id', fn () => $this->pay(5, ['account_id' => $old->id]));
        $this->pay(5, ['account_id' => $new->id]);
        $this->reverse($before, ['kind' => 'refund', 'returned_on' => '2026-06-20'], $this->overseer());
        $this->assertSame([10000, 9500], [$this->balance($old), $this->balance($new)]);
    }

    private function overseer(): User
    {
        return $this->createUser($this->tenantA, uniqid().'@a.test', ['assistance_distributions.reverse', 'financial_transactions.reverse', 'financial_accounts.oversee'], [], ['organization_wide_access' => true]);
    }

    private function pay(string|int $amount, array $attributes = [], ?User $actor = null): Distribution
    {
        return $this->act(DistributionService::class, 'deliver', $actor ?? $this->admin, $this->request, $this->delivery([$this->money->id => $amount], ['delivery_method' => 'cash', ...$attributes]));
    }

    private function reverse(Distribution $distribution, array $attributes, ?User $actor = null): Distribution
    {
        return $this->act(DistributionService::class, 'reverse', $actor ?? $this->reverser, $distribution, ['reason' => 'x', ...$attributes]);
    }

    private function paymentOf(Distribution $distribution, bool $nested = true): ?FinancialTransaction
    {
        $find = fn () => FinancialTransaction::where('assistance_distribution_id', $distribution->id)->whereNull('reverses_transaction_id')->first();

        return $nested ? $this->asTenant($this->tenantA, $find) : $find();
    }

    private function everything(): array
    {
        return array_map($this->rows(...), ['assistance_requests', 'assistance_allocations', 'assistance_distributions', 'assistance_distribution_items', 'financial_transactions']);
    }

    private function assertFails(callable $callback): void
    {
        try {
            $callback();
        } catch (RuntimeException $e) {
            $this->assertSame('Invented failure', $e->getMessage());

            return;
        }
        $this->fail('Nothing failed.');
    }

    private function assignTo(string $account, User $user): void
    {
        $this->asTenant($this->tenantA, fn () => $this->app->make(AccountService::class)->assign($this->admin, FinancialAccount::findOrFail($account), ['user_id' => $user->id, 'is_custodian' => false]));
    }

    private function grant(User $user, array $permissions): void
    {
        $this->asTenant($this->tenantA, fn () => $this->attachRole($user, $this->createRole('extra-'.uniqid(), $permissions)));
    }
}
