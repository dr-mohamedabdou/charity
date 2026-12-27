<?php

namespace Tests\Feature\Finance;

use App\Domain\Assistance\Services\AllocationService;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDOException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\TestWith;

/** What PostgreSQL alone refuses about deliveries and payments, using plain queries as the runtime role. */
class PaymentIsolationTest extends PaymentTestCase
{
    private const CHECK = '23514';

    private FinancialAccount $box;

    private User $payer;

    private User $reverser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->payer = $this->createUser($this->tenantA, 'payer@a.test', ['assistance_distributions.record', 'financial_transactions.record_expense', 'financial_accounts.oversee'], ['A1']);
        $this->reverser = $this->createUser($this->tenantA, 'reverser@a.test', ['assistance_distributions.reverse', 'financial_transactions.reverse', 'financial_accounts.oversee'], ['A1']);
    }

    public function test_a_delivery_of_money_and_its_payment_must_match(): void
    {
        $this->begin();
        $bank = $this->account('BANK', 500, ['type' => 'bank']);
        $shared = $this->account('ORG', 500, ['branch_id' => null]);
        $foreign = $this->account('FAR', 500, ['branch_id' => $this->branches['A2']]);
        $wide = $this->createUser($this->tenantA, 'wide@a.test', ['assistance_distributions.record', 'financial_transactions.record_expense', 'financial_accounts.oversee'], [], ['organization_wide_access' => true]);
        $by = ['recorded_by_user_id' => $wide->id];
        $this->write();
        $this->write($by, ['source_account_id' => $shared->id, 'branch_id' => $this->branches['A1'], ...$by]);
        $vouchers = $this->account('VOUCHERS', 50, ['type' => 'voucher']);
        $before = count($this->rows('assistance_distributions'));

        foreach ([
            'nothing' => [[], null],
            'draft' => [[], ['status' => 'draft']],
            'less' => [[], ['amount' => 9]],
            'more' => [[], ['amount' => 11]],
            'another day' => [[], ['transaction_date' => '2026-06-20']],
            'another category' => [[], ['category_id' => $this->category('expense', 'other')]],
            'another method' => [[], ['method' => 'other']],
            'no method' => [[], ['method' => null]],
            'an account of another type' => [[], ['source_account_id' => $bank->id]],
            'cash for a transfer' => [['delivery_method' => 'bank_transfer'], ['method' => 'bank_transfer']],
            'cash for a wallet' => [['delivery_method' => 'e_wallet'], ['method' => 'e_wallet']],
            'no branch' => [$by, ['source_account_id' => $shared->id, 'branch_id' => null, ...$by]],
            'an account of another branch' => [$by, ['source_account_id' => $foreign->id, ...$by]],
            'recorded by someone else' => [[], ['recorded_by_user_id' => $wide->id, 'posted_by_user_id' => $this->payer->id]],
            'posted by someone else' => [[], ['posted_by_user_id' => $wide->id]],
            'income' => [[], ['type' => 'income', 'source_account_id' => null, 'destination_account_id' => $this->box->id, 'category_id' => $this->category('income')]],
            'a voucher without a payment' => [['delivery_method' => 'voucher'], null],
            'a voucher from a bank' => [['delivery_method' => 'voucher'], ['method' => 'voucher', 'source_account_id' => $bank->id]],
            'a voucher from a cashbox' => [['delivery_method' => 'voucher'], ['method' => 'voucher']],
            'a voucher paid in another way' => [['delivery_method' => 'voucher'], ['source_account_id' => $vouchers->id]],
            'more vouchers than there are' => [['delivery_method' => 'voucher', 'quantity' => 51], ['method' => 'voucher', 'source_account_id' => $vouchers->id, 'amount' => 51]],
            'cash from vouchers' => [[], ['source_account_id' => $vouchers->id]],
            'goods' => [['kind' => 'in_kind', 'delivery_method' => 'collection'], []],
        ] as $name => [$delivery, $payment]) {
            $this->assertRefused($name, fn () => $this->write($delivery, $payment));
        }
        $this->assertCount($before, $this->rows('assistance_distributions'));
        $this->write(['delivery_method' => 'voucher', 'quantity' => 50], ['method' => 'voucher', 'source_account_id' => $vouchers->id, 'amount' => 50]);
        // What needs none is saved without one.
        $this->write(['kind' => 'in_kind', 'delivery_method' => 'collection'], null);
    }

    public function test_the_match_cannot_be_avoided_by_when_or_from_where_it_is_checked(): void
    {
        [$early] = $this->write(['distributed_on' => '2026-06-17'], null);
        $this->begin();
        $this->takeBack($early, null, [], null);
        // At the commit itself.
        try {
            $this->write([], null, check: false);
            $this->fail('A delivery was saved without its payment.');
        } catch (PDOException $e) {
            $this->assertSame(self::CHECK, $e->getCode());
        }
        $this->assertRefused('no items', fn () => $this->checked(fn () => $this->insertDelivery([], items: false)));
        // Checked early, and then changed.
        $this->act(AllocationService::class, 'release', $this->admin, $this->money, ['reason' => 'x']);
        [$this->money, $second] = [$this->allocate($this->request, 500), $this->allocate($this->request, 500)];
        $this->assertRefused('more items', fn () => $this->write(then: function (string $delivery) use ($second) {
            DB::table('assistance_distribution_items')->insert(['tenant_id' => $this->tenantA->id, 'distribution_id' => $delivery, 'assistance_request_id' => $this->request->id, 'allocation_id' => $second->id, 'quantity' => 1]);
        }));
        // From another tenant, or none.
        foreach ([$this->tenantB->id, ''] as $tenant) {
            $this->assertRefused("tenant {$tenant}", fn () => $this->withDatabaseTenant($this->tenantA, function () use ($tenant) {
                $this->insertDelivery([]);
                DB::select("select set_config('app.current_tenant_id', ?, true)", [$tenant]);
                DB::statement('set constraints all immediate');
            }));
        }
        // At a level that would not see a setup or closing. Nothing is paid here, so no check of a payment refuses it.
        $again = ['distributed_on' => '2026-06-17', 'replaces_distribution_id' => $early];
        try {
            DB::statement('set session characteristics as transaction isolation level repeatable read');
            $this->assertRefused('isolation', fn () => $this->write($again, null));
        } finally {
            DB::statement('set session characteristics as transaction isolation level read committed');
        }
        $this->write($again, null);
    }

    public function test_the_application_does_not_depend_on_the_default_of_the_server(): void
    {
        putenv('PGOPTIONS=-c default_transaction_isolation=serializable');
        try {
            DB::purge();
            $this->assertSame('serializable', DB::scalar('select reset_val from pg_settings where name = ?', ['default_transaction_isolation']));
            $this->assertSame('read committed', $this->withDatabaseTenant($this->tenantA, fn () => DB::scalar("select current_setting('transaction_isolation')")));
        } finally {
            putenv('PGOPTIONS');
            DB::purge();
        }
    }

    public function test_a_delivery_is_paid_once_and_only_with_it(): void
    {
        $earlier = $this->withDatabaseTenant($this->tenantA, fn () => $this->insertDelivery(['distributed_on' => '2026-06-17']));
        // Not before the setup.
        $this->box = $this->account('EARLY', 50);
        $category = $this->category('expense');
        $this->assertRefused('no setup', fn () => $this->withDatabaseTenant($this->tenantA, function () use ($earlier, $category) {
            $this->insertPayment($earlier, ['transaction_date' => '2026-06-18', 'category_id' => $category]);
            DB::statement('set constraints all immediate');
        }));

        $this->begin();
        [$paid] = $this->write();
        $this->assertSqlState('23505', fn () => $this->checked(fn () => $this->insertPayment($paid)));
        $this->assertRefused('historical', fn () => $this->checked(fn () => $this->insertPayment($earlier)));
        $this->assertSqlState('23503', fn () => $this->checked(fn () => $this->insertPayment((string) Str::uuid())));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->checked(fn () => DB::table('financial_transactions')->update(['assistance_distribution_id' => null])));
        $this->assertRefused('a transfer', fn () => $this->checked(fn () => $this->insertPayment($earlier, ['type' => 'transfer', 'category_id' => null, 'branch_id' => null, 'method' => null, 'destination_account_id' => $this->elsewhere()])));
        // Dated in closed books, which includes everything before the start.
        $this->assertRefused('before the start', fn () => $this->write(['distributed_on' => '2026-06-17'], null));
        $this->assertRefused('a voucher before the start', fn () => $this->write(['distributed_on' => '2026-06-17', 'delivery_method' => 'voucher'], null));
        $this->write(['distributed_on' => '2026-06-17', 'kind' => 'in_kind', 'delivery_method' => 'collection'], null);
        // The final approver, who has every right here.
        $this->grantAll($this->director);
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->write(['recorded_by_user_id' => $this->director->id], ['recorded_by_user_id' => $this->director->id]));
    }

    public function test_a_delivery_and_its_payment_are_reversed_together(): void
    {
        $this->begin();
        [$delivery, $payment] = $this->write();
        $other = $this->createUser($this->tenantA, 'other@a.test');
        $this->grantAll($other);
        $this->grantAll($this->payer);

        foreach ([
            'only the delivery' => [[], null],
            'only the payment' => [null, []],
            'no kind' => [['reversal_kind' => null], []],
            'an unknown kind' => [['reversal_kind' => 'x'], []],
            'another kind' => [['reversal_kind' => 'refund', 'returned_on' => '2026-06-19'], []],
            'a refund without a day' => [['reversal_kind' => 'refund'], ['reversal_kind' => 'refund']],
            'a refund of another day' => [['reversal_kind' => 'refund', 'returned_on' => '2026-06-19'], ['reversal_kind' => 'refund', 'transaction_date' => '2026-06-20']],
            'a correction with a day' => [['returned_on' => '2026-06-19'], []],
            'the person who delivered' => [['reversed_by_user_id' => $this->payer->id], ['recorded_by_user_id' => $this->payer->id]],
            'two people' => [[], ['recorded_by_user_id' => $other->id, 'posted_by_user_id' => $this->reverser->id]],
            'posted by another' => [[], ['posted_by_user_id' => $other->id]],
            'only a draft' => [[], ['status' => 'draft']],
            'without naming the delivery' => [[], ['assistance_distribution_id' => null]],
        ] as $name => [$back, $undoing]) {
            $this->assertRefused($name, fn () => $this->takeBack($delivery, $payment, $back, $undoing));
        }
        $this->takeBack($delivery, $payment);
        $this->assertSame(50000, $this->balance($this->box));
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame(0, DB::table('assistance_distributions')->where('id', $delivery)->update(['reversal_kind' => 'refund'])));

        // An ordinary expense cannot be reversed in the name of a delivery either.
        $ordinary = $this->checked(function () {
            $id = $this->insertPayment(null, ['recorded_by_user_id' => $this->admin->id, 'category_id' => $this->category('expense', 'other')]);
            $this->markPosted($id);

            return $id;
        });
        $this->assertRefused('ordinary', fn () => $this->takeBack($delivery, $ordinary, null));
        // Two people are still needed for anything that is not a delivery.
        $this->assertRefused('alone', fn () => $this->checked(fn () => $this->markPosted($this->insertPayment(null, ['category_id' => $this->category('expense', 'other')]), $this->payer->id)));
        // An old voucher has a kind of reversal, although nothing was paid. Goods have none.
        $voucher = $this->oldVoucher(10, '2026-06-19')->id;
        foreach ([['reversal_kind' => null], ['reversal_kind' => 'x'], ['reversed_by_user_id' => $this->admin->id]] as $i => $back) {
            $this->assertRefused("voucher {$i}", fn () => $this->takeBack($voucher, null, $back, null));
        }
        $this->assertRefused('voucher with a day', fn () => $this->takeBack($voucher, null, ['reversal_kind' => 'refund', 'returned_on' => '2026-06-19'], null));
        $this->takeBack($voucher, null, ['reversal_kind' => 'refund'], null);
        [$goods] = $this->write(['kind' => 'in_kind', 'delivery_method' => 'collection'], null);
        $this->assertRefused('goods', fn () => $this->takeBack($goods, null, [], null));
        $this->takeBack($goods, null, ['reversal_kind' => null], null);
    }

    public function test_money_from_before_the_start_comes_back_as_income(): void
    {
        $deliveries = $this->withDatabaseTenant($this->tenantA, fn () => [$this->insertDelivery(['distributed_on' => '2026-06-17']), $this->insertDelivery(['distributed_on' => '2026-06-17']), $this->insertDelivery(['distributed_on' => '2026-06-17'])]);
        $this->begin();
        $back = ['reversal_kind' => 'refund', 'returned_on' => '2026-06-19'];
        $income = ['type' => 'income', 'category_id' => $this->category('income'), 'method' => null, 'reverses_transaction_id' => null, 'reversal_kind' => null, 'reversal_reason' => null];
        $other = $this->createUser($this->tenantA, 'other@a.test');
        $this->grantAll($other);

        foreach ([
            'nothing' => [$back, null],
            'a correction with money' => [[], $income],
            'less' => [$back, [...$income, 'amount' => 9]],
            'another day' => [$back, [...$income, 'transaction_date' => '2026-06-20']],
            'money that was back before the start' => [[...$back, 'returned_on' => '2026-06-17'], $income],
            'back before it was given' => [[...$back, 'returned_on' => '2026-06-16'], null],
            'another category' => [$back, [...$income, 'category_id' => $this->category('income', 'other')]],
            'recorded by another' => [$back, [...$income, 'recorded_by_user_id' => $other->id, 'posted_by_user_id' => $this->reverser->id]],
            'posted by another' => [$back, [...$income, 'posted_by_user_id' => $other->id]],
            'an expense' => [$back, [...$income, 'type' => 'expense', 'category_id' => $this->category('expense'), 'source_account_id' => $this->box->id, 'destination_account_id' => null]],
            'not reversed' => [null, $income],
            'the person who delivered' => [[...$back, 'reversed_by_user_id' => $this->payer->id], null],
        ] as $name => [$delivery, $payment]) {
            $this->assertRefused($name, fn () => $this->takeBack($deliveries[0], null, $delivery, $payment));
        }
        $this->takeBack($deliveries[0], null, $back, $income);
        $this->takeBack($deliveries[1], null, [], null);
        // Back before the start, so the opening balances hold it already.
        $this->takeBack($deliveries[2], null, [...$back, 'returned_on' => '2026-06-17'], null);
        $this->assertSame(51000, $this->balance($this->box));
    }

    public function test_whoever_pays_must_be_allowed_to(): void
    {
        $this->begin();
        $all = ['assistance_distributions.record', 'financial_transactions.record_expense', 'financial_accounts.oversee'];
        $user = fn (array $permissions, array $branches = ['A1'], array $attributes = []) => $this->createUser($this->tenantA, uniqid().'@a.test', $permissions, $branches, $attributes);
        $pays = fn (User $user, array $payment = []) => $this->write(['recorded_by_user_id' => $user->id], ['recorded_by_user_id' => $user->id, ...$payment]);
        $assign = fn (FinancialAccount $account, User $user, ?string $endedAt = null) => $this->withDatabaseTenant($this->tenantA, function () use ($account, $user, $endedAt) {
            $id = (string) Str::uuid();
            DB::table('financial_account_assignments')->insert(['id' => $id, 'tenant_id' => $this->tenantA->id, 'financial_account_id' => $account->id, 'user_id' => $user->id, 'assigned_by_user_id' => $this->admin->id]);
            if ($endedAt !== null) {
                DB::table('financial_account_assignments')->where('id', $id)->update(['ended_at' => $endedAt, 'ended_by_user_id' => $this->admin->id]);
            }
        });

        $assigned = $user(array_slice($all, 0, 2));
        $this->assertRefused('not assigned', fn () => $pays($assigned));
        $assign($this->account('ELSE'), $assigned);
        $assign($this->box, $user([]));
        $this->assertRefused('assigned to another account', fn () => $pays($assigned));
        $assign($this->box, $assigned, now()->toIso8601String());
        $this->assertRefused('assigned before', fn () => $pays($assigned));
        $assign($this->box, $assigned);
        $pays($assigned);

        foreach (['may not deliver' => [$all[1], $all[2]], 'may not pay' => [$all[0], $all[2]]] as $name => $permissions) {
            $this->assertRefused($name, fn () => $pays($user($permissions)));
        }
        $this->assertRefused('another branch', fn () => $pays($user($all, ['A2'])));
        $this->assertRefused('inactive', fn () => $pays($user($all, ['A1'], ['is_active' => false])));
        $shared = $this->account('ORG', 500, ['branch_id' => null]);
        $this->assertRefused('only one branch', fn () => $pays($user($all), ['source_account_id' => $shared->id, 'branch_id' => $this->branches['A1']]));

        $former = $user($all);
        $this->owner()->transaction(function ($owner) use ($former) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $this->assertSame(1, $owner->table('roles')->whereIn('id', $owner->table('user_roles')->where('user_id', $former->id)->select('role_id'))->update(['is_active' => false]));
        });
        $this->assertRefused('an inactive role', fn () => $pays($former));

        // Taking back needs the other two.
        [$delivery, $payment] = $this->write();
        foreach ([$all, ['assistance_distributions.reverse', $all[2]], ['financial_transactions.reverse', $all[2]], ['assistance_distributions.reverse', 'financial_transactions.reverse']] as $i => $permissions) {
            $person = $user($permissions);
            $this->assertRefused("taking back {$i}", fn () => $this->takeBack($delivery, $payment, ['reversed_by_user_id' => $person->id], ['recorded_by_user_id' => $person->id]));
        }
        // The rights of whoever paid no longer matter then.
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('users')->where('id', $this->payer->id)->update(['is_active' => false]));
        $this->takeBack($delivery, $payment);
    }

    public function test_only_a_reversed_delivery_from_before_the_start_is_replaced_and_once(): void
    {
        $old = fn () => $this->withDatabaseTenant($this->tenantA, fn () => $this->insertDelivery(['distributed_on' => '2026-06-17']));
        [$first, $standing] = [$old(), $old()];
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('assistance_distributions')->where('id', $first)->update(['reversed_at' => now(), 'reversed_by_user_id' => $this->reverser->id, 'reversal_reason' => 'x']));
        $again = fn (string $replaced, array $attributes = []) => $this->write(['distributed_on' => '2026-06-17', 'replaces_distribution_id' => $replaced, ...$attributes], null);
        $this->assertRefused('before the setup', fn () => $again($first));
        $this->begin();
        [$later, $payment] = $this->write();
        $this->takeBack($later, $payment);

        foreach ([
            'not reversed' => [$standing],
            'made after the start' => [$later],
            'dated after the start' => [$first, ['distributed_on' => '2026-06-18']],
            'larger' => [$first, ['quantity' => 11]],
            'goods' => [$first, ['kind' => 'in_kind', 'delivery_method' => 'collection']],
            'nothing that exists' => [(string) Str::uuid()],
        ] as $name => $arguments) {
            $this->assertRefused($name, fn () => $again(...$arguments));
        }
        $this->assertRefused('with a payment', fn () => $this->write(['distributed_on' => '2026-06-17', 'replaces_distribution_id' => $first], ['transaction_date' => '2026-06-18']));
        $this->assertRefused('after the start and paid', fn () => $this->write(['distributed_on' => '2026-06-18', 'replaces_distribution_id' => $first], ['transaction_date' => '2026-06-18']));
        $second = $this->approved(['assistance_type_id' => $this->supportType('second', ['requires_eligibility' => false])->id]);
        $elsewhere = $this->allocate($second, 100)->id;
        $this->assertSqlState('23503', fn () => $again($first, ['assistance_request_id' => $second->id, 'allocation_id' => $elsewhere]));

        [$smaller] = $again($first, ['quantity' => 6]);
        $this->assertSqlState('23505', fn () => $again($first, ['quantity' => 6]));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('assistance_distributions')->where('id', $smaller)->update(['replaces_distribution_id' => null])));
        // What counts is what was recorded at first, however often it is replaced.
        $this->takeBack($smaller, null, [], null);
        $this->assertRefused('larger than at first', fn () => $again($smaller, ['quantity' => 11]));
        $again($smaller, ['quantity' => 10]);
        $this->assertSame(50000, $this->balance($this->box));
    }

    public function test_income_from_a_refund_is_corrected_with_the_replacement_and_by_someone_else(): void
    {
        $old = $this->withDatabaseTenant($this->tenantA, fn () => $this->insertDelivery(['distributed_on' => '2026-06-17']));
        $this->begin();
        $income = ['type' => 'income', 'category_id' => $this->category('income'), 'method' => null];
        $this->takeBack($old, null, ['reversal_kind' => 'refund', 'returned_on' => '2026-06-19'], [...$income, 'reverses_transaction_id' => null, 'reversal_kind' => null, 'reversal_reason' => null]);
        $refund = $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_transactions')->where('assistance_distribution_id', $old)->value('id'));
        $this->assertSame(51000, $this->balance($this->box));
        $correcting = ['assistance_distributions.record', 'financial_transactions.reverse', 'financial_accounts.oversee'];
        $corrector = $this->createUser($this->tenantA, 'corrector@a.test', $correcting, ['A1']);
        $another = $this->createUser($this->tenantA, 'another@a.test', $correcting, ['A1']);
        $this->grantAll($this->reverser);

        $again = fn (?array $delivery, ?array $correction, ?User $by = null) => $this->checked(function () use ($old, $refund, $income, $corrector, $delivery, $correction, $by) {
            $by ??= $corrector;
            if ($delivery !== null) {
                $this->insertDelivery(['distributed_on' => '2026-06-17', 'replaces_distribution_id' => $old, 'recorded_by_user_id' => $by->id, ...$delivery]);
            }
            if ($correction !== null) {
                $id = $this->insertPayment($old, [...$income, 'source_account_id' => $this->box->id, 'recorded_by_user_id' => $by->id, 'reverses_transaction_id' => $refund,
                    'reversal_kind' => 'correction', 'reversal_reason' => 'x', ...array_diff_key($correction, ['posted_by_user_id' => 1])]);
                $this->markPosted($id, $correction['posted_by_user_id'] ?? $correction['recorded_by_user_id'] ?? $by->id);
            }
        });

        foreach ([
            'only the delivery' => [[], null],
            'only the correction' => [null, []],
            'whoever recorded the refund' => [[], [], $this->reverser],
            'recorded by someone else' => [[], ['recorded_by_user_id' => $another->id, 'posted_by_user_id' => $corrector->id]],
            'recorded and posted by someone else' => [[], ['recorded_by_user_id' => $another->id]],
            'posted by someone else' => [[], ['posted_by_user_id' => $another->id]],
            'a refund of the refund' => [[], ['reversal_kind' => 'refund']],
            'another delivery' => [[], ['assistance_distribution_id' => null]],
            'may not reverse' => [[], [], $this->createUser($this->tenantA, 'r1@a.test', ['assistance_distributions.record', 'financial_accounts.oversee'], ['A1'])],
            'may not deliver' => [[], [], $this->createUser($this->tenantA, 'r2@a.test', ['financial_transactions.reverse', 'financial_accounts.oversee'], ['A1'])],
            'may not use the account' => [[], [], $this->createUser($this->tenantA, 'r3@a.test', array_slice($correcting, 0, 2), ['A1'])],
            'another branch' => [[], [], $this->createUser($this->tenantA, 'r4@a.test', $correcting, ['A2'])],
        ] as $name => $arguments) {
            $this->assertRefused($name, fn () => $again(...$arguments));
        }
        $this->assertSame(51000, $this->balance($this->box));
        $again([], []);
        $this->assertSame(50000, $this->balance($this->box));
        $this->assertSqlState('23505', fn () => $again(null, []));
        $this->assertSqlState('23505', fn () => $again([], null));
    }

    public function test_vouchers_for_money_need_the_right_to_spend(): void
    {
        $deliverer = $this->createUser($this->tenantA, 'deliverer@a.test', ['assistance_distributions.record'], ['A1']);
        $voucher = fn (User $by, array $attributes = []) => $this->write(['delivery_method' => 'voucher', 'recorded_by_user_id' => $by->id, ...$attributes], null);
        [$early] = $voucher($deliverer, ['distributed_on' => '2026-06-17']);
        $this->begin();
        $all = ['assistance_distributions.record', 'financial_transactions.record_expense'];
        $vouchers = $this->account('VOUCHERS', 50, ['type' => 'voucher']);
        $near = $this->createUser($this->tenantA, 'near@a.test', [...$all, 'financial_accounts.oversee'], ['A1']);
        $paid = fn (User $by) => $this->write(['delivery_method' => 'voucher', 'recorded_by_user_id' => $by->id], ['method' => 'voucher', 'source_account_id' => $vouchers->id, 'recorded_by_user_id' => $by->id]);
        $this->assertRefused('without a payment', fn () => $voucher($near));
        $paid($near);
        // One from before the start is recorded again without an account, so only this right is checked.
        $this->takeBack($early, null, [], null);
        $again = ['distributed_on' => '2026-06-17', 'replaces_distribution_id' => $early];
        foreach (['no right' => $deliverer, 'another branch' => $this->createUser($this->tenantA, 'far@a.test', $all, ['A2']), 'inactive' => $this->createUser($this->tenantA, 'gone@a.test', $all, ['A1'], ['is_active' => false])] as $name => $user) {
            $this->assertRefused($name, fn () => $paid($user));
            $this->assertRefused("{$name}, again", fn () => $voucher($user, $again));
        }
        $voucher($near, $again);
        // Goods need no right to spend.
        $voucher($deliverer, ['kind' => 'in_kind']);
    }

    public function test_vouchers_come_back_as_vouchers_and_money_as_money(): void
    {
        $early = $this->withDatabaseTenant($this->tenantA, fn () => array_map(fn ($method) => $this->insertDelivery(['delivery_method' => $method, 'distributed_on' => '2026-06-17']), ['voucher', 'cash']));
        $this->begin();
        [$vouchers, $others] = [$this->account('VOUCHERS', 50, ['type' => 'voucher']), $this->account('OTHERS', 0, ['type' => 'voucher'])];
        [$voucher, $paid] = $this->write(['delivery_method' => 'voucher'], ['method' => 'voucher', 'source_account_id' => $vouchers->id]);
        [$cash, $spent] = $this->write();
        $back = ['reversal_kind' => 'refund', 'returned_on' => '2026-06-19'];
        $to = fn (FinancialAccount $account) => ['reversal_kind' => 'refund', 'destination_account_id' => $account->id];
        $income = fn (FinancialAccount $account) => ['type' => 'income', 'category_id' => $this->category('income'), 'reverses_transaction_id' => null, 'reversal_kind' => null, 'reversal_reason' => null, 'destination_account_id' => $account->id];

        $this->assertRefused('a voucher as money', fn () => $this->takeBack($voucher, $paid, $back, $to($this->box)));
        $this->assertRefused('a voucher without a day', fn () => $this->takeBack($voucher, $paid, ['reversal_kind' => 'refund'], $to($others)));
        $this->assertRefused('money as vouchers', fn () => $this->takeBack($cash, $spent, $back, $to($vouchers)));
        $this->assertRefused('an early voucher as money', fn () => $this->takeBack($early[0], null, $back, $income($this->box)));
        $this->assertRefused('early money as vouchers', fn () => $this->takeBack($early[1], null, $back, $income($vouchers)));
        $this->takeBack($voucher, $paid, $back, $to($others));
        $this->takeBack($cash, $spent, $back, $to($this->box));
        $this->takeBack($early[0], null, $back, $income($vouchers));
        $this->takeBack($early[1], null, $back, $income($this->box));
        $this->assertSame([5000, 1000, 51000], array_map($this->balance(...), [$vouchers, $others, $this->box]));

        // A draft that is not for a delivery, also when its account is changed.
        $gift = $this->posted($vouchers, 5, '2026-06-19');
        $draft = ['type' => 'income', 'amount' => 5, 'category_id' => $this->category('income', 'other'), 'method' => null, 'transaction_date' => '2026-06-19',
            'reverses_transaction_id' => $gift, 'reversal_kind' => 'refund', 'reversal_reason' => 'x'];
        $this->assertRefused('a gift', fn () => $this->checked(fn () => $this->insertPayment(null, [...$draft, 'source_account_id' => $this->box->id])));
        $id = $this->checked(fn () => $this->insertPayment(null, [...$draft, 'source_account_id' => $others->id]));
        try {
            $this->checked(fn () => DB::table('financial_transactions')->where('id', $id)->update(['source_account_id' => $this->box->id]));
        } catch (PDOException) {
            // Refused by a check or a missing privilege.
        }
        $this->assertSame($others->id, collect($this->rows('financial_transactions'))->firstWhere('id', $id)->source_account_id);
    }

    public function test_only_the_owner_marks_a_voucher_as_never_paid(): void
    {
        $this->begin();
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->write(['delivery_method' => 'voucher', 'before_voucher_accounts' => true], null));
        [$cash] = $this->write();
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->checked(fn () => DB::table('assistance_distributions')->where('id', $cash)->update(['before_voucher_accounts' => true])));
    }

    public function test_an_account_for_vouchers_cannot_be_lost_by_rolling_back(): void
    {
        $this->account('VOUCHERS', 0, ['type' => 'voucher']);
        $this->assertRollbackIsRefused('2027_01_03_000001_hand_out_vouchers_from_accounts.php');
    }

    public function test_a_new_cheque_has_a_number_and_an_old_one_can_still_be_reversed(): void
    {
        foreach ([null, '', '  '] as $number) {
            $this->assertRefused('without a number', fn () => $this->withDatabaseTenant($this->tenantA, fn () => $this->insertDelivery(['delivery_method' => 'cheque', 'payment_reference' => $number])));
        }
        $old = $this->withDatabaseTenant($this->tenantA, fn () => $this->insertDelivery(['delivery_method' => 'cheque', 'payment_reference' => '1', 'distributed_on' => '2026-06-17']));
        $this->owner()->transaction(function ($owner) use ($old) {
            $owner->select("select set_config('app.current_tenant_id', ?, true)", [$this->tenantA->id]);
            $this->assertSame(1, $owner->table('assistance_distributions')->where('id', $old)->update(['payment_reference' => null]));
        });
        $this->begin();
        $this->takeBack($old, null, [], null);
    }

    #[TestWith(['cheque'])]
    #[TestWith(['setup'])]
    #[TestWith(['reversal'])]
    #[TestWith(['payment'])]
    public function test_nothing_new_can_be_lost_by_rolling_back(string $what): void
    {
        $delivery = $this->withDatabaseTenant($this->tenantA, fn () => $this->insertDelivery(['delivery_method' => $what === 'cheque' ? 'cheque' : 'cash', 'payment_reference' => '1', 'distributed_on' => '2026-06-17']));
        if ($what !== 'cheque') {
            $this->begin();
        }
        match ($what) {
            'cheque', 'setup' => null,
            'reversal' => $this->takeBack($delivery, null, [], null),
            'payment' => $this->write(),
        };
        // The latest refuses for the same reasons, so that a rollback never stops halfway.
        $this->assertRollbackIsRefused('2026_12_31_000004_strengthen_payments_of_assistance.php');
        if ($what !== 'cheque') {
            $this->assertRollbackIsRefused('2026_12_31_000003_pay_assistance_from_accounts.php');
        }
    }

    private function begin(): void
    {
        $this->setUpFinance();
        $this->box = $this->account('BOX', 500);
    }

    private function elsewhere(): string
    {
        return DB::table('financial_accounts')->where('id', '<>', $this->box->id)->value('id');
    }

    private function checked(callable $callback): mixed
    {
        return $this->withDatabaseTenant($this->tenantA, function () use ($callback) {
            $result = $callback();
            DB::statement('set constraints all immediate');

            return $result;
        });
    }

    private function grantAll(User $user): void
    {
        $this->asTenant($this->tenantA, fn () => $this->attachRole($user, $this->createRole('all-'.uniqid(), ['assistance_distributions.record', 'assistance_distributions.reverse',
            'financial_transactions.record_expense', 'financial_transactions.reverse', 'financial_accounts.oversee'])));
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('user_branch_access')->insertOrIgnore(['tenant_id' => $this->tenantA->id, 'user_id' => $user->id, 'branch_id' => $this->branches['A1']]));
    }

    /** A delivery of 10, by default in cash and correctly paid. @return array{string, ?string} */
    private function write(array $delivery = [], ?array $payment = [], bool $check = true, ?callable $then = null): array
    {
        return $this->withDatabaseTenant($this->tenantA, function () use ($delivery, $payment, $check, $then) {
            $id = $this->insertDelivery($delivery);
            $paid = $payment === null ? null : $this->insertPayment($id, array_diff_key($payment, ['status' => 1, 'posted_by_user_id' => 1]));
            if ($paid !== null && ($payment['status'] ?? null) !== 'draft') {
                $this->markPosted($paid, $payment['posted_by_user_id'] ?? $payment['recorded_by_user_id'] ?? $this->payer->id);
            }
            if ($check) {
                DB::statement('set constraints all immediate');
            }
            if ($then !== null) {
                $then($id);
            }

            return [$id, $paid];
        });
    }

    private function insertDelivery(array $attributes, bool $items = true): string
    {
        $row = ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantA->id, 'assistance_request_id' => $this->request->id, 'kind' => 'money', 'distributed_on' => '2026-06-19',
            'delivery_method' => 'cash', 'recipient_name' => 'n', 'recipient_relationship' => 'r', 'acknowledgement' => 'none', 'client_reference' => (string) Str::uuid(),
            'recorded_by_user_id' => $this->payer->id, ...array_diff_key($attributes, ['quantity' => 1, 'allocation_id' => 1])];
        DB::table('assistance_distributions')->insert($row);
        if ($items) {
            DB::table('assistance_distribution_items')->insert(['tenant_id' => $this->tenantA->id, 'distribution_id' => $row['id'], 'assistance_request_id' => $row['assistance_request_id'],
                'allocation_id' => $attributes['allocation_id'] ?? ($row['kind'] === 'money' ? $this->money->id : $this->boxes->id), 'quantity' => $attributes['quantity'] ?? ($row['kind'] === 'money' ? 10 : 1)]);
        }

        return $row['id'];
    }

    private function insertPayment(?string $delivery, array $attributes = []): string
    {
        $row = ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantA->id, 'type' => 'expense', 'transaction_date' => '2026-06-19', 'amount' => 10, 'currency' => 'EGP',
            'source_account_id' => $this->box->id, 'category_id' => DB::table('financial_categories')->where('code', 'aid-expense')->value('id'), 'branch_id' => $this->branches['A1'], 'method' => 'cash',
            'client_reference' => (string) Str::uuid(), 'recorded_by_user_id' => $this->payer->id, 'assistance_distribution_id' => $delivery, ...$attributes];
        DB::table('financial_transactions')->insert($row);

        return $row['id'];
    }

    /** By default a correction of both. Null leaves that side as it is. */
    private function takeBack(string $delivery, ?string $payment, ?array $back = [], ?array $undoing = []): void
    {
        $this->checked(function () use ($delivery, $payment, $back, $undoing) {
            if ($back !== null) {
                $this->assertSame(1, DB::table('assistance_distributions')->where('id', $delivery)->update([
                    'reversed_at' => now(), 'reversed_by_user_id' => $this->reverser->id, 'reversal_reason' => 'x', 'reversal_kind' => 'correction', ...$back,
                ]));
            }
            if ($undoing !== null) {
                $id = $this->insertPayment($delivery, ['source_account_id' => null, 'destination_account_id' => $this->box->id, 'method' => null, 'recorded_by_user_id' => $this->reverser->id,
                    'reverses_transaction_id' => $payment, 'reversal_kind' => 'correction', 'reversal_reason' => 'x', ...array_diff_key($undoing, ['status' => 1, 'posted_by_user_id' => 1])]);
                if (($undoing['status'] ?? null) !== 'draft') {
                    $this->markPosted($id, $undoing['posted_by_user_id'] ?? $undoing['recorded_by_user_id'] ?? $this->reverser->id);
                }
            }
        });
    }

    private function assertRefused(string $name, callable $callback): void
    {
        try {
            $this->assertSqlState(self::CHECK, $callback(...));
        } catch (AssertionFailedError $e) {
            $this->fail("{$name}: {$e->getMessage()}");
        }
    }
}
