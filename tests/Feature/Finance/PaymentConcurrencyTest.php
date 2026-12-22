<?php

namespace Tests\Feature\Finance;

use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Services\ClosingService;
use Closure;
use PgSql\Connection;
use Symfony\Component\Process\Process;
use Tests\Feature\RunsConcurrently;

/** Truly simultaneous deliveries, setups and closings, each in its own PHP process or database session. */
class PaymentConcurrencyTest extends PaymentTestCase
{
    use RunsConcurrently;

    protected function setUp(): void
    {
        parent::setUp();
        // The other processes use the real date.
        $this->travelBack();
    }

    public function test_the_same_money_is_not_delivered_or_paid_twice(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 5000);
        // The same rest of an allocation, and then one submission sent twice.
        $this->assertSame(['done', 'refused'], $this->together($this->lockFamily(), fn () => [$this->paying($box, 600), $this->paying($box, 600)]));
        $input = $this->input($box, 100);
        $this->assertSame(['done', 'refused'], $this->together($this->lockFamily(), fn () => [$this->startProcess('pay', $this->request->id, $input), $this->startProcess('pay', $this->request->id, $input)]));
        $this->assertSame(430000, $this->balance($box));
        $this->assertCount(2, $this->rows('assistance_distributions'));
    }

    public function test_two_requests_cannot_spend_the_same_money(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 900);
        $second = $this->approved(['assistance_type_id' => $this->supportType('second', ['requires_eligibility' => false])->id, 'family_id' => $this->family('F9')->id]);
        $allocation = $this->allocate($second, 1000)->id;
        $this->assertSame(['done', 'refused'], $this->together($this->lockAccount($box), fn () => [$this->paying($box, 600), $this->paying($box, 600, $second, $allocation)]));
        $this->assertSame(30000, $this->balance($box));
        $this->assertCount(1, $this->rows('assistance_distributions'));
    }

    public function test_a_delivery_is_taken_back_once(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 900);
        $this->assertSame('done', $this->outcome($this->paying($box, 600)));
        $delivery = $this->rows('assistance_distributions')[0]->id;
        $this->admin = $this->createUser($this->tenantA, 'back@a.test', ['assistance_distributions.reverse', 'financial_transactions.reverse', 'financial_accounts.oversee'], ['A1']);
        $input = json_encode(['kind' => 'correction', 'reason' => 'x']);
        $this->assertSame(['done', 'refused'], $this->together($this->lockFamily(), fn () => [$this->startProcess('take-back', $delivery, $input), $this->startProcess('take-back', $delivery, $input)]));
        $this->assertSame(90000, $this->balance($box));
    }

    public function test_a_setup_waits_for_a_delivery_that_has_begun(): void
    {
        $start = now()->toDateString();
        $delivering = $this->connect();
        $this->insertDelivery($delivering, $start);
        $setup = $this->startProcess('set-up', json_encode($this->setupInput(['starts_on' => $start])), '');
        $this->waitUntilBlocked(1);
        pg_query($delivering, 'commit');
        $this->assertSame('refused', $this->outcome($setup));
        $this->assertSame([], $this->rows('financial_setups'));
    }

    public function test_postgresql_alone_lets_a_setup_wait_for_a_delivery(): void
    {
        $input = $this->setupInput(['starts_on' => now()->toDateString()]);
        $this->act(ClosingService::class, 'close', $this->admin, ['closed_through' => now()->subDay()->toDateString()]);
        [$delivering, $setup] = [$this->connect(), $this->connect()];
        $this->insertDelivery($delivering, $input['starts_on']);
        pg_send_query_params($setup, 'insert into financial_setups (tenant_id, starts_on, assistance_category_id, refund_category_id, set_up_by_user_id) values ($1, $2, $3, $4, $5)',
            [$this->tenantA->id, $input['starts_on'], $input['assistance_category_id'], $input['refund_category_id'], $this->admin->id]);
        $this->waitUntilBlocked(1);
        pg_query($delivering, 'commit');
        $this->assertSame('23514', pg_result_error_field(pg_get_result($setup), PGSQL_DIAG_SQLSTATE));
        pg_close($setup);
    }

    public function test_a_delivery_waits_for_a_setup_that_has_begun(): void
    {
        $input = $this->setupInput(['starts_on' => now()->toDateString()]);
        $setup = $this->connect();
        pg_query_params($setup, 'insert into financial_closings (tenant_id, closed_through, closed_by_user_id) values ($1, $2::date - 1, $3)', [$this->tenantA->id, $input['starts_on'], $this->admin->id]);
        pg_query_params($setup, 'insert into financial_setups (tenant_id, starts_on, assistance_category_id, refund_category_id, set_up_by_user_id) values ($1, $2, $3, $4, $5)',
            [$this->tenantA->id, $input['starts_on'], $input['assistance_category_id'], $input['refund_category_id'], $this->admin->id]);
        // One through the application, and one without it.
        $process = $this->startProcess('deliver', $this->request->id, $this->money->id);
        $this->waitUntilBlocked(1);
        pg_query($setup, 'commit');
        $this->assertSame('refused', $this->outcome($process));

        $direct = $this->connect();
        $this->insertDelivery($direct, $input['starts_on']);
        $this->assertFalse(@pg_query($direct, 'commit'));
        $this->assertStringContainsString('do not match', pg_last_error($direct));
        pg_close($direct);
        $this->assertSame([], $this->rows('assistance_distributions'));
    }

    public function test_a_payment_and_a_closing_wait_for_each_other(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 900);
        $yesterday = now()->subDay()->toDateString();
        $closing = $this->connect();
        pg_query_params($closing, 'insert into financial_closings (tenant_id, closed_through, closed_by_user_id) values ($1, $2, $3)', [$this->tenantA->id, $yesterday, $this->admin->id]);
        $paying = $this->connect();
        pg_send_query_params($paying, $this->deliverySql(), $this->deliveryValues($yesterday));
        $this->waitUntilBlocked(1);
        pg_query($closing, 'commit');
        $this->assertSame('23514', pg_result_error_field(pg_get_result($paying), PGSQL_DIAG_SQLSTATE));
        pg_close($paying);
        // Today is open.
        $this->assertSame('done', $this->outcome($this->paying($box, 5)));
    }

    public function test_a_category_does_not_end_during_a_setup(): void
    {
        $input = $this->setupInput();
        $ending = $this->connect();
        pg_query_params($ending, 'update financial_categories set is_active = false where id = $1', [$input['refund_category_id']]);
        $setup = $this->startProcess('set-up', json_encode($input), '');
        $this->waitUntilBlocked(1);
        pg_query($ending, 'commit');
        // Refused by PostgreSQL, after the application had still seen it active.
        $this->assertStringContainsString('The categories must be active', $this->outcome($setup));
        $this->assertSame([], $this->rows('financial_setups'));
    }

    private function input(FinancialAccount $box, int $amount, ?string $allocation = null): string
    {
        return json_encode($this->delivery([$allocation ?? $this->money->id => $amount], ['delivery_method' => 'cash', 'account_id' => $box->id]));
    }

    private function paying(FinancialAccount $box, int $amount, ?AssistanceRequest $request = null, ?string $allocation = null): Process
    {
        return $this->startProcess('pay', ($request ?? $this->request)->id, $this->input($box, $amount, $allocation));
    }

    private function deliverySql(): string
    {
        return "insert into assistance_distributions (tenant_id, assistance_request_id, kind, distributed_on, delivery_method, recipient_name, recipient_relationship, acknowledgement, client_reference, recorded_by_user_id)
            values ($1, $2, 'money', $3, 'cash', 'n', 'r', 'none', gen_random_uuid(), $4) returning id";
    }

    private function deliveryValues(string $date): array
    {
        return [$this->tenantA->id, $this->request->id, $date, $this->admin->id];
    }

    private function insertDelivery(Connection $connection, string $date): void
    {
        $id = pg_fetch_result(pg_query_params($connection, $this->deliverySql(), $this->deliveryValues($date)), 0, 0);
        pg_query_params($connection, 'insert into assistance_distribution_items (tenant_id, distribution_id, assistance_request_id, allocation_id, quantity) values ($1, $2, $3, $4, 5)',
            [$this->tenantA->id, $id, $this->request->id, $this->money->id]);
    }

    private function lockFamily(): Connection
    {
        $gate = $this->connect();
        pg_query_params($gate, 'select 1 from families where id = $1 for update', [$this->family->id]);

        return $gate;
    }

    private function lockAccount(FinancialAccount $account): Connection
    {
        $gate = $this->connect();
        pg_query_params($gate, 'select 1 from financial_accounts where id = $1 for update', [$account->id]);

        return $gate;
    }

    /** The processes wait at the gate, and then go on together. */
    private function together(Connection $gate, Closure $start): array
    {
        $processes = $start();
        $this->waitUntilBlocked(count($processes));
        pg_query($gate, 'commit');
        $outcomes = array_map($this->outcome(...), $processes);
        sort($outcomes);

        return $outcomes;
    }
}
