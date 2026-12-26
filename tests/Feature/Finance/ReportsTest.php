<?php

namespace Tests\Feature\Finance;

use App\Domain\Assistance\Models\Distribution;
use App\Domain\Assistance\Services\DistributionService;
use App\Domain\Beneficiaries\Services\FamilyService;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\CategoryService;
use App\Domain\Finance\Services\ClosingService;
use App\Domain\Finance\Services\ReportService;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\TenantDatabaseContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\RunsConcurrently;

/** Finance starts on 16 June, and today is 20 June. Everything goes through the real routes. */
class ReportsTest extends PaymentTestCase
{
    use RunsConcurrently;

    private const MIGRATION = '2027_01_02_000001_keep_assistance_reports_of_closed_days.php';

    private const ALL = ['from' => '2026-06-16', 'to' => '2026-06-20'];

    private User $reverser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reverser = $this->createUser($this->tenantA, 'reverser@a.test', ['assistance_distributions.reverse', 'financial_transactions.reverse', 'financial_accounts.oversee'], ['A1']);
    }

    public function test_a_statement_shows_every_movement_with_its_balance(): void
    {
        $this->begin();
        [$box, $bank] = [$this->account(), $this->account('BANK', 0, ['type' => 'bank', 'allows_overdraft' => true])];
        $this->posted($box, 100, '2026-06-16', ['type' => 'opening_balance', 'category_id' => null]);
        $gift = $this->posted($box, 50, '2026-06-18', ['counterparty_name' => 'Invented Payer', 'method' => 'cash', 'description' => 'd', 'reference' => 'R1']);
        // Posted later than the one after it, but dated before.
        $this->spend($box, 30, '2026-06-17');
        $this->move($bank, $box, '0.55', '2026-06-18');
        $this->undo($gift, $box, 50, '2026-06-19', 'refund');
        $wrong = $this->spend($box, 20, '2026-06-19');
        $this->undo($wrong, $box, 20, '2026-06-19', 'correction', 'expense');
        $this->draftOf($box, 7);

        $all = $this->statement($box);
        $this->assertSame(['0.00', '170.55', '100.00', '70.55'], $this->pick($all, 'opening_balance', 'total_in', 'total_out', 'closing_balance'));
        $this->assertSame([
            ['2026-06-16', 'opening_balance', '100.00', null, '100.00', null, null], ['2026-06-17', 'expense', null, '30.00', '70.00', null, null],
            ['2026-06-18', 'income', '50.00', null, '120.00', null, 5], ['2026-06-18', 'transfer', '0.55', null, '120.55', null, null],
            ['2026-06-19', 'income', null, '50.00', '70.55', 2, null], ['2026-06-19', 'expense', null, '20.00', '50.55', null, 7], ['2026-06-19', 'expense', '20.00', null, '70.55', 6, null],
        ], array_map(fn ($line) => $this->pick($line, 'transaction_date', 'type', 'in', 'out', 'balance', 'reverses_number', 'reversed_by_number'), $all['transactions']));
        $this->assertSame(['other-income', 'd', 'R1', 'cash', null], $this->pick($all['transactions'][2], 'category_code', 'description', 'reference', 'method', 'other_account_id'));
        $this->assertSame($bank->id, $all['transactions'][3]['other_account_id']);
        $this->assertSame(['id' => $box->id, 'code' => 'BOX', 'name' => 'Account BOX', 'type' => 'cashbox', 'branch_id' => $this->branches['A1']], $all['account']);
        $this->assertSame(['EGP', false, null], $this->pick($all, 'currency', 'is_closed', 'closing_id'));

        // Part of the period begins with what came before, and does not know of a later reversal.
        $part = $this->statement($box, ['from' => '2026-06-17', 'to' => '2026-06-18']);
        $this->assertSame(['100.00', '50.55', '30.00', '120.55', 3], [...$this->pick($part, 'opening_balance', 'total_in', 'total_out', 'closing_balance'), count($part['transactions'])]);
        $this->assertSame(3, $part['total']);
        $this->assertNull($part['transactions'][1]['reversed_by_number']);
        $this->assertSame(['-0.55', '0.55', '-0.55'], [($other = $this->statement($bank))['closing_balance'], $other['total_out'], $other['transactions'][0]['balance']]);
        $empty = $this->statement($this->account('NEW'));
        $this->assertSame(['0.00', '0.00', '0.00', '0.00', []], $this->pick($empty, 'opening_balance', 'total_in', 'total_out', 'closing_balance', 'transactions'));
    }

    public function test_income_and_expenses_leave_out_transfers_and_count_reversals_once(): void
    {
        $this->begin();
        [$box, $far, $shared] = [$this->account(), $this->account('FAR', 0, ['branch_id' => $this->branches['A2']]), $this->account('ORG', 0, ['branch_id' => null])];
        $this->posted($box, 5000, '2026-06-16', ['type' => 'opening_balance', 'category_id' => null]);
        $gift = $this->category('income', 'gift');
        $this->posted($box, 100, '2026-06-16');
        $this->undo($this->posted($box, 70, '2026-06-17'), $box, 70, '2026-06-17', 'correction');
        $this->posted($shared, 1000, '2026-06-16');
        // Returned from another account, on a later day.
        $this->undo($this->posted($box, 40, '2026-06-17', ['category_id' => $gift]), $shared, 40, '2026-06-19', 'refund', source: $shared);
        $this->posted($far, 8, '2026-06-18');
        $this->posted($shared, 3, '2026-06-18', ['branch_id' => $this->branches['A2']]);
        $this->move($box, $far, 500, '2026-06-18');
        $this->undo($this->move($far, $box, 60, '2026-06-18'), $box, 60, '2026-06-18', 'correction', 'transfer', $box, $far);
        $rent = $this->category('expense', 'rent');
        $this->spend($box, 25, '2026-06-19', ['category_id' => $rent]);
        $this->undo($this->spend($box, 9, '2026-06-19'), $box, 9, '2026-06-20', 'refund', 'expense');
        $this->draftOf($box, 99);

        $income = $this->report('income');
        $figures = fn (array $row) => $this->pick($row, 'recorded', 'corrected', 'refunded', 'total');
        $this->assertSame(['1221.00', '70.00', '40.00', '1111.00'], $figures($income));
        $this->assertSame(['gift-income' => ['40.00', '0.00', '40.00', '0.00'], 'other-income' => ['1181.00', '70.00', '0.00', '1111.00']], array_map($figures, array_column($income['categories'], null, 'code')));
        $this->assertSame([['A1', ['210.00', '70.00', '40.00', '100.00']], ['A2', ['11.00', '0.00', '0.00', '11.00']], [null, ['1000.00', '0.00', '0.00', '1000.00']]],
            array_map(fn ($row) => [$row['branch']['code'] ?? null, $figures($row)], $income['branches']));
        $this->assertSame(['id' => $gift, 'code' => 'gift-income', 'name' => 'n'], array_slice($income['categories'][0], 0, 3));

        $expenses = $this->report('expenses');
        $this->assertSame([['34.00', '0.00', '9.00', '25.00'], ['other-expense', 'rent-expense']], [$figures($expenses), array_column($expenses['categories'], 'code')]);
        // A reversal belongs to the day of its own date.
        $this->assertSame(['0.00', '0.00', '40.00', '-40.00'], $figures($this->report('income', ['from' => '2026-06-19', 'to' => '2026-06-20'])));
        $this->assertSame([['11.00'], '11.00'], [array_column(($a2 = $this->report('income', ['branch_id' => $this->branches['A2']]))['branches'], 'total'), $a2['total']]);

        $summary = $this->report('summary');
        $this->assertSame(['1111.00', '25.00', '0.00', '1086.00'], $this->pick($summary, 'income', 'expenses', 'assistance_expenses', 'net'));
        $this->assertSame(['75.00', '11.00', '1000.00'], array_column($summary['branches'], 'net'));
        $nothing = $this->report('summary', ['from' => '2026-06-01', 'to' => '2026-06-02']);
        $this->assertSame(['0.00', '0.00', '0.00', '0.00', []], $this->pick($nothing, 'income', 'expenses', 'assistance_expenses', 'net', 'branches'));
        $this->assertSame(['0.00', []], $this->pick($this->report('expenses', ['from' => '2026-06-01', 'to' => '2026-06-02']), 'total', 'categories'));
    }

    public function test_balances_at_the_end_of_a_day(): void
    {
        $this->begin();
        [$box, $bank, $new] = [$this->account(), $this->account('BANK', 0, ['type' => 'bank', 'branch_id' => null, 'allows_overdraft' => true]), $this->account('NEW')];
        $this->posted($box, 100, '2026-06-17');
        $this->move($bank, $box, '40.25', '2026-06-19');
        $ended = $this->account('OLD');
        $this->posted($ended, 5, '2026-06-17');
        $this->spend($ended, 5, '2026-06-18');
        $this->act(AccountService::class, 'deactivate', $this->admin, $ended, ['reason' => 'x']);
        $this->draftOf($box, 1);
        $this->move($box, $new, 1, '2026-06-20', false);
        $of = fn (array $report, string ...$keys) => array_map(fn ($row) => $this->pick($row, 'code', ...$keys), $report['accounts']);

        $now = $this->report('balances', []);
        $this->assertSame([['BANK', '-40.25', 0], ['BOX', '140.25', 2], ['NEW', '0.00', 1], ['OLD', '0.00', 0]], $of($now, 'balance', 'drafts'));
        $this->assertSame(['2026-06-20', ['bank' => '-40.25', 'cashbox' => '140.25'], '100.00'], $this->pick($now, 'as_of', 'by_type', 'total'));
        $before = $this->report('balances', ['as_of' => '2026-06-17']);
        $this->assertSame([['BOX', '100.00'], ['OLD', '5.00']], $of($before, 'balance'));
        $this->assertSame('105.00', $before['total']);
        $this->assertArrayNotHasKey('drafts', $before['accounts'][0]);
        $this->assertSame([[], '0.00'], $this->pick($this->report('balances', ['as_of' => '2026-06-01']), 'accounts', 'total'));
    }

    public function test_paid_assistance_is_kept_apart_from_what_was_not_paid(): void
    {
        // Before the start: one stays, one was wrong, and the money of one came back afterwards.
        $early = fn (int $amount) => $this->give($amount, ['distributed_on' => '2026-06-15']);
        [$kept, $wrong, $back] = [$early(1), $early(2), $early(4)];
        $this->give(3, ['distributed_on' => '2026-06-15', 'delivery_method' => 'voucher']);
        $this->begin();
        $box = $this->account();
        $this->posted($box, 1000, '2026-06-16');
        $this->takeBack($wrong, 'correction');
        $this->takeBack($back, 'refund', ['returned_on' => '2026-06-17', 'account_id' => $box->id]);

        $pay = fn (int $amount, string $date) => $this->give($amount, ['delivery_method' => 'cash', 'account_id' => $box->id, 'distributed_on' => $date]);
        $pay(100, '2026-06-17');
        $this->takeBack($pay(50, '2026-06-18'), 'correction');
        $this->takeBack($pay(30, '2026-06-18'), 'refund', ['returned_on' => '2026-06-19']);
        $voucher = fn (int $amount, string $date) => $this->give($amount, ['delivery_method' => 'voucher', 'distributed_on' => $date]);
        $voucher(200, '2026-06-18');
        $this->takeBack($voucher(10, '2026-06-19'), 'correction');
        $this->deliver($this->request, [$this->boxes->id => 2], ['delivery_method' => 'collection']);
        // Neither is assistance.
        $this->spend($box, 7, '2026-06-18');
        $this->posted($box, 9, '2026-06-18', ['category_id' => $this->category('income')]);

        $report = $this->report('assistance-payments');
        $this->assertSame([
            'paid' => ['recorded' => '180.00', 'corrected' => '50.00', 'refunded' => '30.00', 'total' => '100.00'], 'returned_from_before_start' => '4.00',
            'vouchers' => ['delivered' => '210.00', 'reversed' => '10.00', 'total' => '200.00'], 'not_recorded' => ['delivered' => '0.00', 'reversed' => '6.00', 'total' => '-6.00'],
        ], $total = array_intersect_key($report, array_flip(['paid', 'returned_from_before_start', 'vouchers', 'not_recorded'])));
        $this->assertSame([['branch' => ['id' => $this->branches['A1'], 'code' => 'A1', 'name' => 'Branch A1'], ...$total]], $report['branches']);
        $this->assertSame([['2026-06-17', '100.00', 'paid', null], ['2026-06-18', '50.00', 'paid', '2026-06-18'], ['2026-06-18', '30.00', 'paid', '2026-06-19'],
            ['2026-06-18', '200.00', 'voucher', null], ['2026-06-19', '10.00', 'voucher', '2026-06-20']],
            array_map(fn ($line) => $this->pick($line, 'distributed_on', 'amount', 'payment', 'reversed_on'), $report['deliveries']));
        $this->assertSame($this->fresh($this->request)->request_number, $report['deliveries'][0]['assistance_request_number']);
        $this->assertStringNotContainsString('Neighbour', json_encode($report));
        // The same money in the other reports.
        $this->assertSame(['107.00', '100.00'], $this->pick($this->report('summary'), 'expenses', 'assistance_expenses'));
        $this->assertSame('100.00', array_column($this->report('expenses')['categories'], 'total', 'code')['aid-expense']);

        $first = $this->report('assistance-payments', ['from' => '2026-06-15', 'to' => '2026-06-18']);
        $this->assertSame(['130.00', '4.00', '203.00', '7.00'], [$first['paid']['total'], $first['returned_from_before_start'], $first['vouchers']['total'], $first['not_recorded']['total']]);
        $this->assertSame([null, null, null, null], array_column(array_filter($first['deliveries'], fn ($line) => $line['distributed_on'] === '2026-06-15'), 'reversed_on'));
        $this->assertSame(['7.00', '0.00'], [($before = $this->report('assistance-payments', ['from' => '2026-06-15', 'to' => '2026-06-15']))['not_recorded']['delivered'], $before['paid']['total']]);
        $this->assertSame([false, true], [$before['is_closed'], $this->report('summary', ['from' => '2026-06-15', 'to' => '2026-06-15'])['is_closed']]);

        // Recorded again: the income is corrected, and the delivery counts on its old day.
        $this->give(4, ['distributed_on' => '2026-06-15', 'replaces_distribution_id' => $back->id]);
        $after = $this->report('assistance-payments', ['from' => '2026-06-15', 'to' => '2026-06-20']);
        $this->assertSame(['0.00', '5.00', '100.00'], [$after['returned_from_before_start'], $after['not_recorded']['total'], $after['paid']['total']]);
        $this->assertSame('not_recorded', $this->fresh($kept)->payment_status);
    }

    public function test_without_setup_deliveries_are_reported_as_not_recorded(): void
    {
        $this->give(5, ['distributed_on' => '2026-06-17']);
        $report = $this->report('assistance-payments');
        $this->assertSame(['0.00', '5.00', false], [$report['paid']['total'], $report['not_recorded']['total'], $report['is_closed']]);
        $this->assertSame('0.00', $this->report('balances', [])['total']);
    }

    public function test_reports_agree_with_an_independent_calculation(): void
    {
        mt_srand(20260620);
        $this->begin();
        $accounts = [$this->account('X1', 0, ['type' => 'bank', 'allows_overdraft' => true]), $this->account('X2', 0, ['type' => 'bank', 'allows_overdraft' => true, 'branch_id' => $this->branches['A2']]), $this->account('X3', 0, ['type' => 'bank', 'allows_overdraft' => true, 'branch_id' => null])];
        $day = fn (int $first = 16) => '2026-06-'.mt_rand($first, 20);
        $moves = [];
        for ($i = 0; $i < 45; $i++) {
            [$n, $amount, $date] = [mt_rand(0, 2), mt_rand(1, 99999), $day()];
            $value = sprintf('%d.%02d', intdiv($amount, 100), $amount % 100);
            $type = ['income', 'expense', 'transfer'][mt_rand(0, 2)];
            $other = ($n + 1) % 3;
            $id = match ($type) {
                'income' => $this->posted($accounts[$n], 0, $date, ['amount' => $value]),
                'expense' => $this->spend($accounts[$n], $value, $date),
                'transfer' => $this->move($accounts[$n], $accounts[$other], $value, $date),
            };
            $moves[] = [$type, $date, $amount, $n, $other, 1];
            if (mt_rand(0, 2) === 0) {
                $on = $day((int) substr($date, -2));
                $this->undo($id, $accounts[$n], $value, $on, 'correction', $type, $type === 'transfer' ? $accounts[$other] : null, $type === 'transfer' ? $accounts[$n] : null);
                $moves[] = [$type, $on, $amount, $n, $other, -1];
            }
        }

        foreach (['2026-06-16', '2026-06-17', '2026-06-18', '2026-06-19', '2026-06-20'] as $to) {
            [$held, $income, $expenses, $byBranch] = [[0, 0, 0], 0, 0, [0, 0, 0]];
            foreach ($moves as [$type, $date, $amount, $n, $other, $sign]) {
                if ($date > $to) {
                    continue;
                }
                $held[$n] += $sign * ($type === 'income' ? $amount : -$amount);
                $held[$other] += $type === 'transfer' ? $sign * $amount : 0;
                $income += $type === 'income' ? $sign * $amount : 0;
                $expenses += $type === 'expense' ? $sign * $amount : 0;
                $byBranch[$n] += $type === 'transfer' ? 0 : $sign * ($type === 'income' ? $amount : -$amount);
            }
            $cents = fn (string $value) => (int) str_replace('.', '', $value);
            $balances = array_column($this->report('balances', ['as_of' => $to])['accounts'], 'balance', 'code');
            foreach ($accounts as $n => $account) {
                $this->assertSame($held[$n], $cents($balances[$account->code] ?? '0.00'));
                $statement = $this->statement($account, ['from' => '2026-06-16', 'to' => $to]);
                $this->assertSame($held[$n], $cents($statement['closing_balance']));
                $this->assertSame($statement['closing_balance'], end($statement['transactions'])['balance'] ?? '0.00');
            }
            $summary = $this->report('summary', ['from' => '2026-06-16', 'to' => $to]);
            $this->assertSame([$income, $expenses, array_sum($held)], array_map($cents, $this->pick($summary, 'income', 'expenses', 'net')));
            $nets = array_combine(array_map(fn ($row) => $row['branch']['code'] ?? '-', $summary['branches']), array_column($summary['branches'], 'net'));
            $this->assertSame($byBranch, array_map(fn ($code) => $cents($nets[$code] ?? '0.00'), ['A1', 'A2', '-']));
            $this->assertSame($income, $cents($this->report('income', ['from' => '2026-06-16', 'to' => $to])['total']));
        }
    }

    public function test_reports_of_closed_days_can_be_repeated_exactly(): void
    {
        $this->give(5, ['distributed_on' => '2026-06-15']);
        $this->begin();
        $box = $this->account();
        $gift = $this->posted($box, 1000, '2026-06-16', ['counterparty_name' => 'Invented Payer', 'method' => 'cash']);
        $second = $this->posted($box, 60, '2026-06-18');
        $wrong = $this->give(15, ['delivery_method' => 'cash', 'account_id' => $box->id, 'distributed_on' => '2026-06-17']);
        $paid = $this->give(100, ['delivery_method' => 'cash', 'account_id' => $box->id, 'distributed_on' => '2026-06-17']);
        $voucher = $this->give(20, ['delivery_method' => 'voucher', 'distributed_on' => '2026-06-17']);
        $closing = $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-18']);
        $period = ['from' => '2026-06-16', 'to' => '2026-06-18'];
        $all = fn (array $more = []) => [
            $this->statement($box, [...$period, ...$more]), $this->report('balances', ['as_of' => '2026-06-18', ...$more]),
            ...array_map(fn ($name) => $this->report($name, [...$period, ...$more]), ['income', 'expenses', 'assistance-payments', 'summary']),
        ];
        $before = $all();
        foreach ($before as $report) {
            $this->assertSame([true, $closing->id], $this->pick($report, 'is_closed', 'closing_id'));
        }
        $this->assertSame($before, $all(['closing_id' => $closing->id]));

        // Reversals of closed days get open dates, so the closed ones stay as they were.
        $this->undo($gift, $box, 1000, '2026-06-20', 'correction', holds: 2000);
        $this->takeBack($paid, 'refund', ['returned_on' => '2026-06-19']);
        $this->takeBack($voucher, 'correction');
        $new = $this->account('NEW');
        $this->posted($new, 3, '2026-06-19');
        $this->assertSame($before, $all());

        // Opened again and changed, the days look different now, but not in the earlier reports.
        $this->act(ClosingService::class, 'reopen', $this->admin, ['closed_through' => '2026-06-15', 'reason' => 'x']);
        $this->assertSame($before, $all(['closing_id' => $closing->id]));
        $this->posted($box, 11, '2026-06-17');
        // Corrections, now with dates inside the period.
        $this->undo($second, $box, 60, '2026-06-18', 'correction');
        $this->takeBack($wrong, 'correction');
        $this->posted($new, 12, '2026-06-17');
        $this->give(40, ['delivery_method' => 'voucher', 'distributed_on' => '2026-06-17']);
        $this->give(30, ['delivery_method' => 'cash', 'account_id' => $box->id, 'distributed_on' => '2026-06-17']);
        $this->assertSame($before, $all(['closing_id' => $closing->id]));
        [$statement, $balances, $income, , $assistance] = $all();
        $this->assertSame(['881.00', '893.00', '1023.00', '130.00', '60.00', false, null], [$statement['closing_balance'], $balances['total'], $income['total'],
            $assistance['paid']['total'], $assistance['vouchers']['delivered'], $income['is_closed'], $income['closing_id']]);

        // Closed again, both versions remain.
        $second = $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-18']);
        $this->assertSame($all(), $all(['closing_id' => $second->id]));
        $this->assertSame('1023.00', $all()[2]['total']);
        $this->assertSame($before, $all(['closing_id' => $closing->id]));
    }

    public function test_a_closing_must_cover_the_days_of_the_report(): void
    {
        $this->begin();
        $closing = $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-18']);
        $user = $this->createUser($this->tenantB, 'b@b.test')->id;
        $foreign = (string) Str::uuid();
        $this->withDatabaseTenant($this->tenantB, fn () => DB::table('financial_closings')->insert(['id' => $foreign, 'tenant_id' => $this->tenantB->id, 'closed_through' => '2026-06-19', 'closed_by_user_id' => $user]));
        foreach ([[$closing->id, '2026-06-19'], [$foreign, '2026-06-18'], [(string) Str::uuid(), '2026-06-18'], ['x', '2026-06-18'], ['', '2026-06-18']] as [$id, $to]) {
            $this->getReport('summary', ['from' => '2026-06-16', 'to' => $to, 'closing_id' => $id])->assertJsonValidationErrorFor('closing_id');
        }
        // One made before this was recorded.
        $this->owner()->transaction(function ($owner) use ($closing) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $this->assertSame(1, $owner->table('financial_closings')->where('id', $closing->id)->update(['last_transaction_number' => null, 'locked_at' => null]));
        });
        $this->getReport('summary', ['from' => '2026-06-16', 'to' => '2026-06-18', 'closing_id' => $closing->id])->assertJsonValidationErrorFor('closing_id');
        // Its ID is not offered either, although the days are closed.
        foreach (['summary', 'income', 'expenses', 'assistance-payments'] as $name) {
            $this->assertSame([true, null], $this->pick($this->report($name, ['to' => '2026-06-18']), 'is_closed', 'closing_id'));
        }
        $this->assertSame([true, null], $this->pick($this->report('balances', ['as_of' => '2026-06-18']), 'is_closed', 'closing_id'));
    }

    public function test_totals_are_limited_to_the_branches_of_the_user(): void
    {
        $this->give(6, ['distributed_on' => '2026-06-15']);
        $this->begin();
        [$box, $shared] = [$this->account(), $this->account('ORG', 0, ['branch_id' => null])];
        $this->posted($box, 100, '2026-06-17');
        $this->posted($shared, 1000, '2026-06-17');
        // The branch it is for counts, not the account.
        $this->posted($shared, 20, '2026-06-17', ['branch_id' => $this->branches['A2']]);
        $this->give(9, ['delivery_method' => 'cash', 'account_id' => $box->id]);
        $this->inB();
        $see = fn (string $name, array $permissions, array $branches) => $this->createUser($this->tenantA, "{$name}@a.test", $permissions, $branches);
        [$near, $far, $none] = [$see('near', [ReportService::VIEW], ['A1']), $see('far', [ReportService::VIEW], ['A2']), $see('none', [ReportService::VIEW], [])];
        $period = ['from' => '2026-06-15', 'to' => '2026-06-20'];

        foreach ([[$near, '100.00', '9.00', '6.00', ['A1']], [$far, '20.00', '0.00', '0.00', ['A2']], [$none, '0.00', '0.00', '0.00', []], [$this->admin, '1120.00', '9.00', '6.00', ['A1', 'A2', null]]] as [$user, $income, $paid, $early, $codes]) {
            $this->assertSame($income, $this->report('income', $period, $user)['total']);
            $summary = $this->report('summary', $period, $user);
            $this->assertSame([$income, $paid, $codes], [$summary['income'], $summary['assistance_expenses'], array_map(fn ($row) => $row['branch']['code'] ?? null, $summary['branches'])]);
            $this->assertSame($paid, $this->report('expenses', $period, $user)['total']);
            $assistance = $this->report('assistance-payments', $period, $user);
            $this->assertSame([$paid, $early], [$assistance['paid']['total'], $assistance['not_recorded']['total']]);
        }
        $this->assertSame(['0.00', '6.00'], array_map(fn ($code) => $this->report('assistance-payments', [...$period, 'branch_id' => $this->branches[$code]])['not_recorded']['total'], ['A2', 'A1']));
        // Another branch, one of another organization, and one that does not exist look the same.
        foreach (['income', 'expenses', 'summary', 'assistance-payments'] as $name) {
            $refusals = array_map(fn ($id) => $this->getReport($name, [...$period, 'branch_id' => $id], $near)->assertForbidden()->json('message'), [$this->branches['A2'], $this->branches['B1'], (string) Str::uuid()]);
            $this->assertCount(1, array_unique($refusals));
            $this->getReport($name, [...$period, 'branch_id' => $this->branches['B1']])->assertForbidden();
            $this->getReport($name, [...$period, 'branch_id' => $this->branches['A1']], $near)->assertOk();
        }
        // Single deliveries are for those who may see deliveries, and in their branches only.
        $this->assertArrayNotHasKey('deliveries', $this->report('assistance-payments', $period, $near));
        $both = [ReportService::VIEW, 'assistance_distributions.view'];
        $this->assertCount(2, $this->report('assistance-payments', $period, $see('near2', $both, ['A1']))['deliveries']);
        $this->assertSame([], $this->report('assistance-payments', $period, $see('far2', $both, ['A2']))['deliveries']);
    }

    public function test_accounts_are_limited_to_those_the_user_may_use(): void
    {
        $this->begin();
        [$box, $second, $far, $shared] = [$this->account(), $this->account('BOX2'), $this->account('FAR', 0, ['branch_id' => $this->branches['A2']]), $this->account('ORG', 0, ['branch_id' => null])];
        foreach ([$box, $second, $far, $shared] as $i => $account) {
            $this->posted($account, 10 ** $i, '2026-06-17', ['counterparty_name' => 'Invented Payer', 'method' => 'cash']);
        }
        $theirs = $this->inB();
        $rights = ['financial_accounts.view_balances', 'financial_transactions.view'];
        $user = fn (string $name, array $permissions, array $branches = ['A1'], array $attributes = []) => $this->createUser($this->tenantA, "{$name}@a.test", $permissions, $branches, $attributes);
        $cashier = $user('cashier', $rights);
        $assignment = $this->act(AccountService::class, 'assign', $this->admin, $box, ['user_id' => $cashier->id]);
        $overseer = $user('overseer', [...$rights, 'financial_accounts.oversee', 'financial_transactions.view_sensitive']);

        foreach ([[$cashier, ['BOX'], '1.00'], [$overseer, ['BOX', 'BOX2'], '11.00'], [$user('all', [...$rights, 'financial_accounts.oversee'], [], ['organization_wide_access' => true]), ['BOX', 'BOX2', 'FAR', 'ORG'], '1111.00'],
            [$user('manager', [...$rights, 'financial_accounts.manage']), [], '0.00']] as [$who, $codes, $total]) {
            $report = $this->report('balances', [], $who);
            $this->assertSame([$codes, $total, $total], [array_column($report['accounts'], 'code'), $report['total'], $report['by_type']['cashbox'] ?? '0.00']);
            foreach (['BOX' => $box, 'BOX2' => $second, 'FAR' => $far, 'ORG' => $shared] as $code => $account) {
                $this->assertSame(in_array($code, $codes, true) ? 200 : 403, $this->getStatement($account->id, self::ALL, $who)->status());
            }
        }
        $this->getStatement($theirs, self::ALL)->assertNotFound();
        // Both permissions are needed for a statement. Seeing totals of a branch opens no account.
        foreach ([[$rights[0]], [$rights[1]], [ReportService::VIEW]] as $i => $permissions) {
            $this->getStatement($box->id, self::ALL, $user("one{$i}", [...$permissions, 'financial_accounts.oversee']))->assertForbidden();
        }

        $line = $this->statement($box, self::ALL, $cashier)['transactions'][0];
        $this->assertArrayNotHasKey('counterparty_name', $line);
        $this->assertArrayNotHasKey('reversal_reason', $line);
        $this->assertSame('Invented Payer', $this->statement($box, self::ALL, $overseer)['transactions'][0]['counterparty_name']);

        $this->act(AccountService::class, 'endAssignment', $this->admin, $assignment);
        $this->getStatement($box->id, self::ALL, $cashier)->assertForbidden();
        $this->assertSame([], $this->report('balances', [], $cashier)['accounts']);
    }

    public function test_periods_are_checked(): void
    {
        $this->begin();
        $box = $this->account();
        foreach ([[[], 'from'], [['from' => '2026-06-17'], 'to'], [['from' => '2026-06-18', 'to' => '2026-06-17'], 'to'], [['from' => '2026-06-17', 'to' => '2026-06-21'], 'to'],
            [['from' => 'x', 'to' => '2026-06-17'], 'from'], [['from' => '1899-01-01', 'to' => '2026-06-17'], 'from'], [['from' => ['2026-06-17'], 'to' => '2026-06-17'], 'from']] as [$input, $field]) {
            foreach (['income', 'expenses', 'summary', 'assistance-payments'] as $name) {
                $this->getReport($name, $input)->assertJsonValidationErrorFor($field);
            }
            $this->getStatement($box->id, $input)->assertJsonValidationErrorFor($field);
        }
        // Lists cover a leap year at most, totals any time.
        [$year, $more] = [['from' => '2025-06-20', 'to' => '2026-06-20'], ['from' => '2025-06-19', 'to' => '2026-06-20']];
        $this->getStatement($box->id, $year)->assertOk();
        $this->getStatement($box->id, $more)->assertJsonValidationErrorFor('to');
        $this->getReport('assistance-payments', $more)->assertJsonValidationErrorFor('to');
        $this->getReport('summary', $more)->assertOk();
        $this->getStatement($box->id, [...self::ALL, 'branch_id' => $this->branches['A1']])->assertJsonValidationErrorFor('branch_id');
        $this->getReport('summary', [...self::ALL, 'branch_id' => 'x'])->assertJsonValidationErrorFor('branch_id');
        foreach (['2026-06-21', '', 'x'] as $day) {
            $this->getReport('balances', ['as_of' => $day])->assertJsonValidationErrorFor('as_of');
        }
        // Today is that of the organization, where it is already the 21st.
        $this->travelTo('2026-06-20 22:30:00');
        $this->getReport('balances', [])->assertOk()->assertJson(['as_of' => '2026-06-21']);
    }

    /** @return array<string, array{string}> */
    public static function reports(): array
    {
        return array_combine($names = ['statement', 'balances', 'income', 'expenses', 'assistance-payments', 'summary'], array_map(fn ($name) => [$name], $names));
    }

    /** Another session posts and closes between the first two queries that read transactions. */
    #[DataProvider('reports')]
    public function test_a_report_shows_one_moment(string $name): void
    {
        $this->begin();
        $box = $this->account();
        $this->posted($box, 500, '2026-06-17');
        $this->spend($box, 40, '2026-06-17');
        $this->give(30, ['delivery_method' => 'cash', 'account_id' => $box->id, 'distributed_on' => '2026-06-17']);
        $drafts = [$this->draftOf($box, 7), $this->draftOf($box, 2, 'expense')];
        $get = fn () => $name === 'statement' ? $this->statement($box, self::ALL) : $this->report($name, $name === 'balances' ? [] : self::ALL);
        $before = $get();

        $isDone = false;
        $queries = 0;
        DB::listen(function ($query) use (&$isDone, &$queries, $drafts) {
            // Before the first of them runs, the moment has already been chosen by the first query of the request.
            if ($isDone || ! str_contains($query->sql, 'financial_closings')) {
                $queries += $isDone ? 1 : 0;

                return;
            }
            $isDone = true;
            $other = $this->connect();
            foreach ($drafts as $i => $id) {
                $this->assertSame(1, pg_affected_rows(pg_query_params($other, "update financial_transactions set status = 'posted', transaction_number = $1, posted_at = now(), posted_by_user_id = $2 where id = $3", [100 + $i, $this->checker->id, $id])));
            }
            pg_query_params($other, 'insert into financial_closings (tenant_id, closed_through, closed_by_user_id) values ($1, $2, $3)', [$this->tenantA->id, '2026-06-20', $this->admin->id]);
            pg_query($other, 'commit');
        });
        $this->assertSame($before, $get());
        $this->assertTrue($isDone);
        $this->assertGreaterThan(0, $queries, 'Nothing was read after the change.');
        $after = $get();
        $this->assertTrue($after['is_closed']);
        if ($name !== 'assistance-payments') {
            $this->assertNotEquals(array_diff_key($before, ['is_closed' => 1, 'closing_id' => 1]), array_diff_key($after, ['is_closed' => 1, 'closing_id' => 1]));
        }
    }

    public function test_reports_need_a_snapshot_and_write_nothing(): void
    {
        $run = fn (string $service, bool $isSnapshot) => $this->app->make(TenantDatabaseContext::class)->run($this->tenantA->id, fn () => $service === ReportService::class
            ? $this->app->make($service)->balances($this->admin, []) : $this->app->make($service)->create($this->admin, ['code' => 'x', 'name' => 'x', 'direction' => 'income']), isSnapshot: $isSnapshot);
        $this->assertSame('0.00', $run(ReportService::class, true)['total']);
        $this->assertSqlState('25006', fn () => $run(CategoryService::class, true));
        // The next transaction on the same connection is an ordinary one.
        $this->assertSame('x', $run(CategoryService::class, false)->code);
        $this->expectException(LogicException::class);
        $run(ReportService::class, false);
    }

    /** A closing that began first still covers the posting that it waited for. */
    public function test_a_closing_covers_the_postings_it_waited_for(): void
    {
        $this->begin();
        $box = $this->account();
        $this->posted($box, 5, '2026-06-17');
        $draft = $this->draftOf($box, 7, attributes: ['transaction_date' => '2026-06-18']);
        // Its transaction begins first, so its own time is before that of the posting.
        [$closing, $posting] = [$this->connect(), $this->connect()];
        pg_query_params($posting, "update financial_transactions set status = 'posted', transaction_number = 2, posted_at = now(), posted_by_user_id = $1 where id = $2", [$this->checker->id, $draft]);
        pg_send_query_params($closing, 'insert into financial_closings (tenant_id, closed_through, closed_by_user_id) values ($1, $2, $3) returning id', [$this->tenantA->id, '2026-06-18', $this->admin->id]);
        $this->waitUntilBlocked(1);
        pg_query($posting, 'commit');
        $id = pg_fetch_result(pg_get_result($closing), 0, 0);
        while (pg_get_result($closing) !== false);
        pg_query($closing, 'commit');

        $row = collect($this->rows('financial_closings'))->firstWhere('id', $id);
        $this->assertSame(2, $row->last_transaction_number);
        $this->assertLessThan(collect($this->rows('financial_transactions'))->firstWhere('id', $draft)->posted_at, $row->created_at);
        $this->assertSame('12.00', $this->report('income', ['from' => '2026-06-16', 'to' => '2026-06-18', 'closing_id' => $id])['total']);
    }

    public function test_an_assistance_report_offers_only_a_closing_that_repeats_it(): void
    {
        $period = ['from' => '2026-06-15', 'to' => '2026-06-15'];
        $wrong = $this->give(5, ['distributed_on' => '2026-06-15']);
        $figures = fn (array $input) => $this->pick($this->report('assistance-payments', $input), 'is_closed', 'closing_id', 'not_recorded', 'deliveries');
        $delivered = fn (array $input) => [($report = $figures($input))[0], $report[1], $report[2]['delivered'], array_column($report[3], 'amount')];
        // Without a setup, closed days still take deliveries.
        $first = $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-14'])->id;
        $this->assertSame([false, null, '0.00', []], $delivered(['from' => '2026-06-14', 'to' => '2026-06-14']));
        $this->begin();
        $closing = $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_closings')->orderByDesc('number')->value('id'));
        $this->assertNotSame($first, $closing);
        $named = $figures([...$period, 'closing_id' => $closing]);
        $this->assertSame([true, $closing], array_slice($named, 0, 2));

        $this->takeBack($wrong, 'correction');
        $this->give(4, ['distributed_on' => '2026-06-15', 'replaces_distribution_id' => $wrong->id]);
        $this->assertSame([false, null, '9.00', ['5.00', '4.00']], $delivered($period));
        $this->assertSame([false, null], array_slice($figures(['from' => '2026-06-15', 'to' => '2026-06-18']), 0, 2));
        $this->assertSame($named, $figures([...$period, 'closing_id' => $closing]));

        // From the start, whatever is offered repeats the report.
        $next = $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-18'])->id;
        $report = $this->report('assistance-payments', $closed = ['from' => '2026-06-16', 'to' => '2026-06-18']);
        $this->assertSame([true, $next], $this->pick($report, 'is_closed', 'closing_id'));
        $this->assertSame($report, $this->report('assistance-payments', [...$closed, 'closing_id' => $next]));
        $this->assertSame([true, $next, '9.00', ['5.00', '4.00']], $delivered([...$period, 'closing_id' => $next]));
    }

    public function test_deliveries_dated_in_closed_days_before_the_setup_are_not_called_closed(): void
    {
        $closing = $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-18'])->id;
        $period = ['from' => '2026-06-16', 'to' => '2026-06-18'];
        $this->assertSame([false, null], $this->pick($this->report('assistance-payments', $period), 'is_closed', 'closing_id'));
        $this->give(5, ['distributed_on' => '2026-06-17']);
        $this->assertSame('5.00', $this->report('assistance-payments', $period)['not_recorded']['total']);
        $this->assertSame('0.00', $this->report('assistance-payments', [...$period, 'closing_id' => $closing])['not_recorded']['total']);
        // Nothing can be posted there, so the other reports are closed.
        $this->assertSame([true, $closing], $this->pick($this->report('summary', $period), 'is_closed', 'closing_id'));
    }

    public function test_a_delivery_that_waited_for_a_closing_is_not_part_of_it(): void
    {
        // Its transaction begins first, so its own time is before that of the closing.
        [$delivering, $closing] = [$this->connect(), $this->connect()];
        $id = (string) Str::uuid();
        pg_query($delivering, 'select now()');
        $closed = pg_fetch_result(pg_query_params($closing, 'insert into financial_closings (tenant_id, closed_through, closed_by_user_id) values ($1, $2, $3) returning id', [$this->tenantA->id, '2026-06-18', $this->admin->id]), 0, 0);
        pg_send_query_params($delivering, "insert into assistance_distributions (id, tenant_id, assistance_request_id, distributed_on, delivery_method, recipient_name, recipient_relationship, acknowledgement, client_reference, recorded_by_user_id, kind)
            values ($1, $2, $3, '2026-06-17', 'cash', 'Invented', 'Neighbour', 'verbal', $4, $5, 'money')", [$id, $this->tenantA->id, $this->request->id, (string) Str::uuid(), $this->admin->id]);
        $this->waitUntilBlocked(1);
        pg_query($closing, 'commit');
        while (pg_get_result($delivering) !== false);
        $this->assertNotFalse(pg_query_params($delivering, 'insert into assistance_distribution_items (tenant_id, distribution_id, assistance_request_id, allocation_id, quantity) values ($1, $2, $3, $4, 6)', [$this->tenantA->id, $id, $this->request->id, $this->money->id]));
        $this->assertNotFalse(pg_query($delivering, 'commit'));

        $this->assertLessThan(collect($this->rows('financial_closings'))->firstWhere('id', $closed)->locked_at, collect($this->rows('assistance_distributions'))->firstWhere('id', $id)->created_at);
        $delivered = fn (array $input) => $this->report('assistance-payments', ['from' => '2026-06-16', 'to' => '2026-06-18', ...$input])['not_recorded']['delivered'];
        $this->assertSame(['6.00', '0.00'], [$delivered([]), $delivered(['closing_id' => $closed])]);
    }

    public function test_the_day_of_a_reversal_is_fixed_and_open(): void
    {
        $this->begin();
        $voucher = $this->give(20, ['delivery_method' => 'voucher', 'distributed_on' => '2026-06-17']);
        $other = $this->give(1, ['delivery_method' => 'voucher', 'distributed_on' => '2026-06-17']);
        $this->travelTo('2026-06-19 22:30:00'); // The 20th in Cairo.
        $this->takeBack($voucher, 'correction');
        $this->travelTo('2026-06-21 12:00:00');
        $closing = $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => '2026-06-19'])->id;
        $period = ['from' => '2026-06-16', 'to' => '2026-06-19', 'closing_id' => $closing];
        $before = $this->report('assistance-payments', $period);
        $this->assertSame(['21.00', '0.00'], $this->pick($before['vouchers'], 'delivered', 'reversed'));
        $this->assertSame('20.00', $this->report('assistance-payments', ['from' => '2026-06-20', 'to' => '2026-06-20'])['vouchers']['reversed']);

        $reverse = fn (string $time) => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('assistance_distributions')->where('id', $other->id)
            ->update(['reversed_at' => $time, 'reversed_by_user_id' => $this->reverser->id, 'reversal_reason' => 'x', 'reversal_kind' => 'correction']));
        // The last second of the closed day in Cairo, then the first one of the next day.
        $this->assertSqlState('23514', fn () => $reverse('2026-06-19 20:59:59+00'));
        $this->assertSame(1, $reverse('2026-06-19 21:00:00+00'));
        foreach (['reversed_on' => '2026-06-17', 'closings_before' => 0] as $column => $value) {
            $this->assertSqlState('42501', fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('assistance_distributions')->update([$column => $value])));
        }

        // What the closings covered would be lost.
        $this->assertRollbackIsRefused(self::MIGRATION);
        $this->owner()->table('tenants')->where('id', $this->tenantA->id)->update(['timezone' => 'UTC']);
        $this->assertSame($before, $this->report('assistance-payments', $period));
        // Even without closings, the days could not be worked out again.
        $this->owner()->transaction(function ($owner) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $owner->table('financial_closings')->update(['last_transaction_number' => null, 'locked_at' => null]);
        });
        $this->assertRollbackIsRefused(self::MIGRATION);
        $this->owner()->table('tenants')->where('id', $this->tenantA->id)->update(['timezone' => 'Africa/Cairo']);

        // With it as it was, nothing is lost by going back and forward again.
        $owner = $this->owner();
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_owner');
        $owner->beginTransaction();
        try {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $read = fn () => array_map(fn ($table) => $owner->table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), ['assistance_distributions', 'assistance_distribution_items', 'assistance_allocations', 'financial_closings', 'financial_transactions']);
            $rows = $read();
            $this->assertSame([2, 2], [count($rows[0]), count(array_filter(array_column($rows[0], 'reversed_on')))]);
            $migration = require database_path('migrations/'.self::MIGRATION);
            $migration->down();
            $without = $rows;
            $without[0] = array_map(fn ($row) => array_diff_key($row, ['reversed_on' => 1, 'closings_before' => 1]), $rows[0]);
            $this->assertEquals($without, $read());
            $migration->up();
            $this->assertEquals($rows, $read());
        } finally {
            $owner->rollBack();
            DB::setDefaultConnection($default);
        }
    }

    public function test_single_deliveries_follow_the_present_branch_of_the_family(): void
    {
        $this->begin();
        $box = $this->account();
        $this->posted($box, 100, '2026-06-16');
        $this->give(10, ['delivery_method' => 'cash', 'account_id' => $box->id]);
        $this->give(3, ['delivery_method' => 'voucher']);
        [$near, $far, $both] = array_map(fn ($branches) => $this->createUser($this->tenantA, strtolower(implode($branches)).'@a.test', [ReportService::VIEW, 'assistance_distributions.view'], $branches), [['A1'], ['A2'], ['A1', 'A2']]);
        $seen = fn (User $user) => [($report = $this->report('assistance-payments', [], $user))['paid']['total'], $report['vouchers']['total'], count($report['deliveries']), $report['total'],
            $this->send($user, 'GET', "/assistance-requests/{$this->request->id}/distributions")->status()];
        $this->assertSame([['10.00', '3.00', 2, 2, 200], ['0.00', '0.00', 0, 0, 403]], array_map($seen, [$near, $far]));

        $this->act(FamilyService::class, 'moveToBranch', $this->admin, $this->family, ['branch_id' => $this->branches['A2']]);
        // The money was given in the first branch, so its totals stay there.
        $this->assertSame([['10.00', '3.00', 0, 0, 403], ['0.00', '0.00', 0, 0, 200], ['10.00', '3.00', 2, 2, 200], ['10.00', '3.00', 2, 2, 200]], array_map($seen, [$near, $far, $both, $this->admin]));
    }

    public function test_views_of_single_movements_are_logged_without_what_they_show(): void
    {
        $this->begin();
        $box = $this->account('BOX', 7654);
        $this->give(321, ['delivery_method' => 'cash', 'account_id' => $box->id, 'distributed_on' => '2026-06-19']);
        $grants = ['financial_accounts.view_balances', 'financial_accounts.oversee', 'financial_transactions.view', 'financial_reports.view'];
        $reader = $this->createUser($this->tenantA, 'reader@a.test', $grants, ['A1']);
        $this->securityLog->clear();

        // Totals alone are not logged, nor is what was refused.
        foreach (['balances', 'income', 'expenses', 'summary', 'assistance-payments'] as $name) {
            $this->report($name, $name === 'balances' ? [] : self::ALL, $reader);
        }
        $this->getStatement($box->id, self::ALL, $this->reverser)->assertForbidden();
        $this->getStatement($box->id, [...self::ALL, 'page' => 0], $reader)->assertUnprocessable();
        $this->assertSame([], array_values(array_filter($this->loggedEvents(), fn ($event) => str_ends_with($event, '_viewed'))));

        $this->securityLog->clear();
        $this->statement($box, [...self::ALL, 'page' => 2], $reader);
        $this->statement($box);
        $this->report('assistance-payments', [...self::ALL, 'branch_id' => $this->branches['A1']]);
        $views = array_map(fn ($record) => [$record->message, $record->context], $this->securityLog->getRecords());
        $of = fn (User $user, array $details) => ['tenant_id' => $this->tenantA->id, 'actor_id' => $user->id, ...$details];
        $period = [...self::ALL, 'page' => 1, 'per_page' => 500, 'closing_id' => null];
        $statement = ['entity_type' => 'financial_account', 'entity_id' => $box->id, ...$period];
        $this->assertEquals([
            ['financial_account.statement_viewed', $of($reader, [...$statement, 'page' => 2, 'with_names' => false])],
            ['financial_account.statement_viewed', $of($this->admin, [...$statement, 'with_names' => true])],
            ['financial_report.deliveries_viewed', $of($this->admin, ['entity_type' => 'financial_report', 'entity_id' => null, ...$period, 'branch_id' => $this->branches['A1']])],
        ], $views);
    }

    public function test_a_report_says_what_its_totals_cover(): void
    {
        $this->begin();
        $box = $this->account();
        $codes = [ReportService::VIEW, 'financial_accounts.view_balances'];
        $wide = $this->createUser($this->tenantA, 'wide@a.test', $codes, [], ['organization_wide_access' => true]);
        // Every branch is still not what belongs to the whole organization.
        $all = $this->createUser($this->tenantA, 'all@a.test', [...$codes, 'financial_accounts.oversee'], ['A1', 'A2']);

        foreach (['income', 'expenses', 'summary', 'assistance-payments'] as $name) {
            $this->assertSame(['organization', 'organization', 'own_branches'], array_map(fn ($user) => $this->report($name, [], $user)['scope'], [$this->admin, $wide, $all]));
            $this->assertSame(['branch', 'branch'], array_map(fn ($user) => $this->report($name, ['branch_id' => $this->branches['A1']], $user)['scope'], [$this->admin, $all]));
        }
        $this->assertSame(['organization', 'own_accounts', 'own_accounts'], array_map(fn ($user) => $this->report('balances', [], $user)['scope'], [$this->admin, $wide, $all]));
        $this->assertArrayNotHasKey('scope', $this->statement($box));
    }

    public function test_lists_are_read_in_pages_with_the_same_totals(): void
    {
        $this->begin();
        $box = $this->account();
        $this->posted($box, 1000, '2026-06-16');
        foreach (range(1, 6) as $amount) {
            // Several on one day, saved in another order than their dates.
            $this->give($amount, ['delivery_method' => $amount % 2 ? 'cash' : 'voucher', ...($amount % 2 ? ['account_id' => $box->id] : []), 'distributed_on' => '2026-06-'.(20 - $amount % 3)]);
        }
        $this->spend($box, 7, '2026-06-17');

        $reports = ['transactions' => fn (array $input) => $this->statement($box, [...self::ALL, ...$input]), 'deliveries' => fn (array $input) => $this->report('assistance-payments', $input)];
        foreach ($reports as $list => $read) {
            $all = $read([]);
            $count = count($all[$list]);
            $this->assertSame([1, 500, 1, $count], $this->pick($all, 'current_page', 'per_page', 'last_page', 'total'));
            $lines = [];
            foreach (range(1, $last = (int) ceil($count / 2)) as $page) {
                $part = $read(['page' => $page, 'per_page' => 2]);
                $this->assertSame([$page, 2, $last, $count], $this->pick($part, 'current_page', 'per_page', 'last_page', 'total'));
                $this->assertLessThanOrEqual(2, count($part[$list]));
                array_push($lines, ...$part[$list]);
                $other = [$list => 1, 'current_page' => 1, 'per_page' => 1, 'last_page' => 1];
                $this->assertSame(array_diff_key($all, $other), array_diff_key($part, $other));
            }
            $this->assertSame($all[$list], $lines);
            $this->assertSame([], $read(['page' => $last + 1, 'per_page' => 2])[$list]);
        }
        $this->assertSame([5, 6], [count($reports['transactions']([])['transactions']), count($reports['deliveries']([])['deliveries'])]);
        $this->assertSame([1, 1, 0], $this->pick($this->statement($this->account('NEW')), 'current_page', 'last_page', 'total'));

        foreach ([['page' => 0], ['page' => 'x'], ['page' => 1000001], ['per_page' => 0], ['per_page' => 501], ['per_page' => '']] as $input) {
            $this->getStatement($box->id, [...self::ALL, ...$input])->assertJsonValidationErrorFor(key($input));
            $this->getReport('assistance-payments', [...self::ALL, ...$input])->assertJsonValidationErrorFor(key($input));
        }
        // Whoever may not see single deliveries learns nothing from pages.
        $viewer = $this->createUser($this->tenantA, 'v@a.test', [ReportService::VIEW], ['A1']);
        $this->assertSame([], array_intersect(['deliveries', 'total', 'last_page'], array_keys($this->report('assistance-payments', [], $viewer))));
    }

    /** Row-level security does the same, but no query should depend on it alone. */
    public function test_queries_on_items_of_deliveries_name_the_tenant(): void
    {
        $this->begin();
        $this->give(3, ['delivery_method' => 'voucher']);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            if (preg_match('/assistance_distribution_items" as "i"|from "assistance_distribution_items"/', $query->sql)) {
                $queries[] = $query->sql;
            }
        });
        $this->assertSame('3.00', $this->report('assistance-payments')['vouchers']['total']);
        $this->assertCount(2, $queries);
        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression('/"(i|assistance_distribution_items)"\."tenant_id" = ("assistance_distributions"\."tenant_id"|\?)/', $sql);
        }
    }

    private function begin(): void
    {
        $this->setUpFinance(['starts_on' => '2026-06-16']);
    }

    private function give(int $amount, array $attributes): Distribution
    {
        return $this->deliver($this->request, [$this->money->id => $amount], $attributes);
    }

    private function takeBack(Distribution $delivery, string $kind, array $attributes = []): void
    {
        $this->act(DistributionService::class, 'reverse', $this->reverser, $delivery, ['kind' => $kind, 'reason' => 'x', ...$attributes]);
    }

    private function spend(FinancialAccount $account, string|int $amount, string $date, array $attributes = []): string
    {
        return $this->posted($account, 0, $date, ['type' => 'expense', 'amount' => $amount, 'source_account_id' => $account->id, 'destination_account_id' => null, 'category_id' => $this->category('expense', 'other'), ...$attributes]);
    }

    private function move(FinancialAccount $from, FinancialAccount $to, string|int $amount, string $date, bool $isPosted = true): string
    {
        $row = ['type' => 'transfer', 'amount' => $amount, 'source_account_id' => $from->id, 'destination_account_id' => $to->id, 'category_id' => null];

        return $isPosted ? $this->posted($to, 0, $date, $row) : $this->draftOf($to, 0, 'transfer', $row);
    }

    /** Posts a reversal directly, by default in the opposite direction of income or an expense of the account. */
    private function undo(string $id, FinancialAccount $account, string|int $amount, string $date, string $kind, string $type = 'income', ?FinancialAccount $source = null, ?FinancialAccount $destination = null, int $holds = 0): string
    {
        if ($holds > 0) {
            $this->posted($account, $holds, $date);
        }
        $original = $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_transactions')->find($id));

        return $this->posted($account, 0, $date, [
            'type' => $type, 'amount' => $amount, 'category_id' => $original->category_id, 'branch_id' => $original->branch_id, 'reverses_transaction_id' => $id, 'reversal_kind' => $kind, 'reversal_reason' => 'Invented Reason',
            'source_account_id' => $source?->id ?? ($type === 'income' ? $account->id : null), 'destination_account_id' => $destination?->id ?? ($type === 'expense' ? $account->id : null),
        ]);
    }

    private function draftOf(FinancialAccount $account, int $amount, string $type = 'income', array $attributes = []): string
    {
        $id = (string) Str::uuid();
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_transactions')->insert([
            'id' => $id, 'tenant_id' => $this->tenantA->id, 'type' => $type, 'transaction_date' => '2026-06-19', 'amount' => max($amount, 1), 'currency' => 'EGP',
            'source_account_id' => $type === 'income' ? null : $account->id, 'destination_account_id' => $type === 'income' ? $account->id : null,
            'category_id' => $type === 'transfer' ? null : $this->category($type, 'other'), 'client_reference' => (string) Str::uuid(), 'recorded_by_user_id' => $this->admin->id, ...$attributes,
        ]));

        return $id;
    }

    /** Posted income of the other organization, on the same days. Returns its account. */
    private function inB(): string
    {
        [$account, $user, $poster] = [(string) Str::uuid(), $this->createUser($this->tenantB, 'b1@b.test')->id, $this->createUser($this->tenantB, 'b2@b.test')->id];
        $this->withDatabaseTenant($this->tenantB, function () use ($account, $user, $poster) {
            $tenant = ['tenant_id' => $this->tenantB->id];
            [$expense, $income] = array_map(fn ($direction) => DB::table('financial_categories')->insertGetId([...$tenant, 'code' => $direction, 'name' => 'n', 'direction' => $direction]), ['expense', 'income']);
            DB::table('financial_closings')->insert([...$tenant, 'closed_through' => '2026-05-31', 'closed_by_user_id' => $user]);
            DB::table('financial_setups')->insert([...$tenant, 'starts_on' => '2026-06-01', 'assistance_category_id' => $expense, 'refund_category_id' => $income, 'set_up_by_user_id' => $user]);
            DB::table('financial_accounts')->insert([...$tenant, 'id' => $account, 'code' => 'B', 'name' => 'n', 'type' => 'cashbox', 'currency' => $this->tenantB->currency_code, 'branch_id' => $this->branches['B1']]);
            $id = (string) Str::uuid();
            DB::table('financial_transactions')->insert([...$tenant, 'id' => $id, 'type' => 'income', 'transaction_date' => '2026-06-17', 'amount' => 77777, 'currency' => $this->tenantB->currency_code,
                'destination_account_id' => $account, 'category_id' => $income, 'client_reference' => (string) Str::uuid(), 'recorded_by_user_id' => $user]);
            $this->markPosted($id, $poster);
        });

        return $account;
    }

    private function report(string $name, array $input = self::ALL, ?User $user = null): array
    {
        return $this->getReport($name, $name === 'balances' ? $input : [...self::ALL, ...$input], $user)->assertOk()->json();
    }

    private function statement(FinancialAccount $account, array $input = self::ALL, ?User $user = null): array
    {
        return $this->getStatement($account->id, $input, $user)->assertOk()->json();
    }

    private function getStatement(string $account, array $input, ?User $user = null): TestResponse
    {
        return $this->send($user ?? $this->admin, 'GET', "/financial-accounts/{$account}/statement?".http_build_query($input));
    }

    private function getReport(string $name, array $input, ?User $user = null): TestResponse
    {
        return $this->send($user ?? $this->admin, 'GET', "/financial-reports/{$name}?".http_build_query($input));
    }

    /** @return list<mixed> */
    private function pick(array $row, string ...$keys): array
    {
        return array_map(fn (string $key) => $row[$key], $keys);
    }
}
