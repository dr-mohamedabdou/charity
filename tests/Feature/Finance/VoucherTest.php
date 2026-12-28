<?php

namespace Tests\Feature\Finance;

use App\Domain\Assistance\Models\Distribution;
use App\Domain\Assistance\Services\DistributionService;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\ClosingService;
use App\Domain\Finance\Services\ReversalService;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Str;

/** Vouchers for money are bought in advance: buying them is a transfer, and handing them out is the expense. */
class VoucherTest extends PaymentTestCase
{
    private User $second;

    private FinancialAccount $vouchers;

    private FinancialAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->second = $this->createUser($this->tenantA, 'second@a.test', ['assistance_distributions.reverse', 'financial_transactions.reverse', 'financial_transactions.post', 'financial_accounts.oversee'], ['A1']);
    }

    public function test_vouchers_are_bought_handed_out_and_lost(): void
    {
        $this->begin();
        $this->assertInvalid('account_id', fn () => $this->hand(1, null));
        $this->assertInvalid('amount', fn () => $this->hand(1));

        // Bought at a discount: 950 are paid for 1000. Neither is an expense.
        $purchase = $this->act(TransactionService::class, 'recordTransfer', $this->admin, [...$this->input(950), 'source_account_id' => $this->bank->id, 'destination_account_id' => $this->vouchers->id]);
        $this->assertForbidden(fn () => $this->confirm($purchase, $this->admin));
        $this->confirm($purchase);
        $this->confirm($this->record('income', 50));
        $this->assertSame([5000, 100000], [$this->balance($this->bank), $this->balance($this->vouchers)]);
        $this->assertSame(['0.00', '0.00'], [$this->report('expenses')['total'], $this->report('assistance-payments')['paid']['total']]);

        $given = $this->hand(200);
        $this->assertSame('paid', $given->payment_status);
        $this->assertSame(80000, $this->balance($this->vouchers));
        $payment = $this->asTenant($this->tenantA, fn () => $this->fresh($given)->payment);
        $this->assertSame(['voucher', $this->vouchers->id, '200.00'], [$payment->method->value, $payment->source_account_id, $payment->amount]);

        $lost = $this->record('expense', 30);
        $this->assertForbidden(fn () => $this->confirm($lost, $this->admin));
        $this->confirm($lost);
        $this->assertSame(77000, $this->balance($this->vouchers));
        $this->assertInvalid('amount', fn () => $this->hand('770.01'));

        $assistance = $this->report('assistance-payments');
        $this->assertSame(['200.00', '0.00', '0.00'], [$assistance['paid']['total'], $assistance['vouchers']['total'], $assistance['not_recorded']['total']]);
        $this->assertSame([['voucher', 'paid', '200.00']], array_map(fn ($line) => [$line['delivery_method'], $line['payment'], $line['amount']], $assistance['deliveries']));
        $summary = $this->report('summary');
        $this->assertSame(['230.00', '200.00'], [$summary['expenses'], $summary['assistance_expenses']]);
        $this->assertSame(['bank' => '50.00', 'voucher' => '770.00'], $this->report('balances', [])['by_type']);
    }

    public function test_returned_vouchers_go_back_to_an_account_for_vouchers(): void
    {
        $this->begin(100);
        $box = $this->account('BOX', 100);
        $others = $this->account('OTHERS', 0, ['type' => 'voucher']);
        $refund = fn (FinancialAccount $to) => ['kind' => 'refund', 'returned_on' => '2026-06-20', 'account_id' => $to->id];
        [$wrong, $back, $elsewhere] = [$this->hand(10), $this->hand(20), $this->hand(30)];

        $this->assertInvalid('returned_on', fn () => $this->takeBack($back, ['kind' => 'refund']));
        foreach ([$box, $this->bank] as $account) {
            $this->assertInvalid('account_id', fn () => $this->takeBack($back, $refund($account)));
        }
        $this->takeBack($wrong, ['kind' => 'correction']);
        $this->assertSame('returned', $this->takeBack($back, ['kind' => 'refund', 'returned_on' => '2026-06-20'])->payment_status);
        $this->takeBack($elsewhere, $refund($others));
        $this->assertSame([7000, 3000, 10000], array_map($this->balance(...), [$this->vouchers, $others, $box]));

        $cash = $this->hand(5, $box, ['delivery_method' => 'cash']);
        $this->assertInvalid('account_id', fn () => $this->takeBack($cash, $refund($this->vouchers)));
        $this->takeBack($cash, $refund($this->bank));

        // What was not a delivery follows the same rule.
        $found = $this->confirm($this->record('expense', 7));
        $undo = fn (FinancialAccount $to) => $this->act(ReversalService::class, 'reverse', $this->admin, $found, ['kind' => 'refund', 'reason' => 'x', 'transaction_date' => '2026-06-20', 'account_id' => $to->id, 'client_reference' => (string) Str::uuid()]);
        $this->assertInvalid('account_id', fn () => $undo($box));
        $this->confirm($undo($others));
        $this->assertSame(3700, $this->balance($others));
    }

    public function test_vouchers_from_before_the_start_come_back_as_income_in_vouchers(): void
    {
        [$first, $second, $counted, $kept] = array_map(fn ($amount) => $this->hand($amount, null, ['distributed_on' => '2026-06-17']), [10, 20, 30, 40]);
        $this->begin();
        $box = $this->account('BOX');
        $this->assertSame('not_recorded', $this->fresh($first)->payment_status);
        $refund = ['kind' => 'refund', 'returned_on' => '2026-06-19'];
        $this->assertInvalid('account_id', fn () => $this->takeBack($first, $refund));
        $this->assertInvalid('account_id', fn () => $this->takeBack($first, [...$refund, 'account_id' => $box->id]));
        $this->takeBack($first, [...$refund, 'account_id' => $this->vouchers->id]);
        $this->takeBack($second, ['kind' => 'correction']);
        // Back before the start, so the opening balance of the vouchers holds it.
        $this->takeBack($counted, ['kind' => 'refund', 'returned_on' => '2026-06-17']);
        $this->assertSame([1000, 0], [$this->balance($this->vouchers), $this->balance($box)]);
        $report = $this->report('assistance-payments', ['from' => '2026-06-17']);
        $this->assertSame(['10.00', ['0.00', '0.00', '0.00'], ['100.00', '60.00', '40.00']], [$report['returned_from_before_start'], array_values($report['vouchers']), array_values($report['not_recorded'])]);
        $this->assertSame('not_recorded', $this->fresh($kept)->payment_status);
        $this->assertSame(['not_recorded'], array_values(array_unique(array_column($report['deliveries'], 'payment'))));
    }

    public function test_vouchers_handed_out_before_they_had_accounts_stay_as_they_are(): void
    {
        $this->begin(100);
        [$kept, $back] = [$this->oldVoucher(10), $this->oldVoucher(20)];
        $this->hand(40);
        $this->assertSame('no_payment', $this->takeBack($back, ['kind' => 'refund'])->payment_status);
        $this->assertSame('no_payment', $this->fresh($kept)->payment_status);
        $this->assertSame(6000, $this->balance($this->vouchers));
        $report = $this->report('assistance-payments');
        $this->assertSame([['delivered' => '30.00', 'reversed' => '20.00', 'total' => '10.00'], '40.00'], [$report['vouchers'], $report['paid']['total']]);
        $this->assertSame(['paid', 'voucher', 'voucher'], collect($report['deliveries'])->pluck('payment')->sort()->values()->all());
        $this->assertArrayNotHasKey('before_voucher_accounts', $kept->toArray());
    }

    public function test_the_value_in_hand_is_kept_like_money(): void
    {
        $this->begin();
        foreach (['account_number' => '1', 'bank_name' => 'x', 'allows_overdraft' => true] as $field => $value) {
            $this->assertInvalid($field, fn () => $this->account('OTHERS', 0, ['type' => 'voucher', $field => $value]));
        }
        // Those that were there at the start, handed out with a date before the opening balance or not at all.
        $opening = $this->act(TransactionService::class, 'recordOpeningBalance', $this->admin, $this->vouchers, ['amount' => 50, 'transaction_date' => '2026-06-19', 'client_reference' => (string) Str::uuid()]);
        $this->confirm($opening);
        $this->assertInvalid('transaction_date', fn () => $this->hand(5, null, ['distributed_on' => '2026-06-18', 'account_id' => $this->vouchers->id]));
        $this->assertInvalid('is_active', fn () => $this->act(AccountService::class, 'deactivate', $this->admin, $this->vouchers, ['reason' => 'x']));

        // Handed out before more were bought: a wrong date, which whoever closes the books has to know of.
        $late = $this->account('LATE', 0, ['type' => 'voucher']);
        $this->posted($late, 5, '2026-06-19');
        $this->hand(5, $late, ['distributed_on' => '2026-06-18']);
        $this->assertInvalid('negative_accounts', fn () => $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-18']));
        $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-18', 'negative_accounts' => 1]);
    }

    private function begin(int $holds = 0): void
    {
        $this->setUpFinance();
        $this->bank = $this->account('BANK', 1000, ['type' => 'bank']);
        $this->vouchers = $this->account('VOUCHERS', $holds, ['type' => 'voucher']);
    }

    private function hand(int|string $amount, ?FinancialAccount $from = null, array $attributes = []): Distribution
    {
        $account = func_num_args() === 1 ? $this->vouchers : $from;

        return $this->deliver($this->request, [$this->money->id => $amount], ['delivery_method' => 'voucher', ...($account === null ? [] : ['account_id' => $account->id]), ...$attributes]);
    }

    private function takeBack(Distribution $distribution, array $attributes): Distribution
    {
        return $this->act(DistributionService::class, 'reverse', $this->second, $distribution, ['reason' => 'x', ...$attributes]);
    }

    private function input(int $amount): array
    {
        return ['amount' => $amount, 'transaction_date' => '2026-06-19', 'client_reference' => (string) Str::uuid()];
    }

    private function record(string $type, int $amount): FinancialTransaction
    {
        return $this->act(TransactionService::class, 'record', $this->admin, [...$this->input($amount), 'type' => $type, 'account_id' => $this->vouchers->id, 'category_id' => $this->category($type, 'other'), 'method' => 'voucher']);
    }

    private function confirm(FinancialTransaction $transaction, ?User $actor = null): FinancialTransaction
    {
        return $this->act(TransactionService::class, 'post', $actor ?? $this->second, $transaction, ['version' => $this->fresh($transaction)->version]);
    }

    private function report(string $name, array $input = ['from' => '2026-06-18', 'to' => '2026-06-20']): array
    {
        $query = $name === 'balances' ? $input : ['from' => '2026-06-18', 'to' => '2026-06-20', ...$input];

        return $this->send($this->admin, 'GET', "/financial-reports/{$name}?".http_build_query($query))->assertOk()->json();
    }
}
