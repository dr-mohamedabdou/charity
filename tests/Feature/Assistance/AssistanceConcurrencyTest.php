<?php

namespace Tests\Feature\Assistance;

use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\RunsConcurrently;

/** Truly simultaneous requests, each in its own PHP process and database session. */
class AssistanceConcurrencyTest extends AssistanceTestCase
{
    use RunsConcurrently;

    protected function setUp(): void
    {
        parent::setUp();

        // The other processes use the real date.
        $this->travelBack();
    }

    public function test_two_people_cannot_both_decide_a_step(): void
    {
        $second = $this->createUser($this->tenantA, 'second@a.test', [], ['A1']);
        $this->shareRole($second, $this->checker);
        $request = $this->submit($this->draft());
        $step = $this->currentStep($request);

        $this->assertOnlyOneSucceeds('approve', $request->id, $step, [$this->checker, $second]);
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame(1, DB::table('approval_actions')->count()));
    }

    public function test_two_drafts_for_the_same_need_cannot_be_started(): void
    {
        $this->assertOnlyOneSucceeds('draft', $this->family->id, $this->food->id);
    }

    public function test_the_same_rest_cannot_be_allocated_or_delivered_twice(): void
    {
        $request = $this->approved();
        $item = $this->approvedItems($request)[0];
        $this->assertOnlyOneSucceeds('allocate', $request->id, $item);

        $allocation = $this->asTenant($this->tenantA, fn () => DB::table('assistance_allocations')->value('id'));
        $this->assertOnlyOneSucceeds('deliver', $request->id, $allocation);
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame(['600.00', '600.00'], [
            DB::table('assistance_approved_items')->where('id', $item)->value('allocated_quantity'),
            DB::table('assistance_allocations')->value('delivered_quantity'),
        ]));
    }

    public function test_a_delivery_takes_account_of_a_suspension_made_at_the_same_time(): void
    {
        $request = $this->approved();
        $allocation = $this->allocate($request, 600);

        $suspending = $this->lockFamily();
        pg_query_params($suspending, "insert into eligibility_history
            (tenant_id, family_id, assistance_type_id, assistance_type_name, decision_number, status, effective_from, decided_on, rationale, decided_by_user_id, created_at)
            values ($1, $2, $3, 'n', 2, 'suspended', '2026-02-01', '2026-02-01', 'r', $4, now())", [$this->tenantA->id, $this->family->id, $this->food->id, $this->admin->id]);
        $process = $this->startProcess('deliver', $request->id, $allocation->id);
        $this->commit($suspending, 1);

        $this->assertSame('refused', $this->outcome($process));
        $this->assertSame('0.00', $this->fresh($allocation)->delivered_quantity);
    }

    public function test_a_delivery_during_a_move_is_recorded_in_the_new_branch(): void
    {
        $request = $this->approved();
        $allocation = $this->allocate($request, 600);

        $moving = $this->connectAs($this->admin, $this->lockFamily());
        pg_query_params($moving, 'update families set branch_id = $1', [$this->branches['A2']]);
        $process = $this->startProcess('deliver', $request->id, $allocation->id);
        $this->commit($moving, 1);

        $this->assertSame('done', $this->outcome($process));
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame($this->branches['A2'], DB::table('assistance_distributions')->value('branch_id')));
    }

    public function test_a_delivery_and_a_release_closing_or_reversal_wait_for_each_other(): void
    {
        foreach (['release', 'close', 'reverse'] as $operation) {
            $request = $this->approved(['assistance_type_id' => $this->supportType($operation, ['requires_eligibility' => false])->id]);
            $allocation = $this->allocate($request, 1000);
            $target = $operation === 'reverse' ? $this->deliver($request, [$allocation->id => 600]) : $allocation;

            $gate = $this->lockFamily();
            $delivery = $this->startProcess('deliver', $request->id, $allocation->id);
            $other = $this->startProcess($operation, $request->id, $target->id);
            $this->commit($gate, 2);

            // Whichever comes first, the other sees its result.
            $delivered = $this->outcome($delivery);
            $this->assertContains($delivered, ['done', 'refused'], $operation);
            $this->assertSame('done', $this->outcome($other), $operation);
            $left = $operation === 'reverse' ? ['0.00', '0.00'] : ['0.00', '1000.00'];
            $this->assertSame($delivered === 'refused' ? $left : ['600.00', $operation === 'reverse' ? '0.00' : '400.00'],
                array_values($this->fresh($allocation)->only('delivered_quantity', 'released_quantity')), $operation);
        }
    }

    public function test_the_currency_cannot_change_while_a_first_request_is_saved(): void
    {
        $change = fn () => $this->owner()->transaction(function ($owner) {
            $owner->statement("set local lock_timeout = '300ms'");

            return $owner->table('tenants')->where('id', $this->tenantA->id)->update(['currency_code' => 'USD']);
        });
        $draft = $this->draft(['items' => []]);
        $saving = $this->connect();
        pg_query_params($saving, "insert into assistance_request_items (tenant_id, revision_id, line_number, kind, quantity, unit)
            select tenant_id, id, 1, 'money', 5, 'EGP' from assistance_request_revisions where assistance_request_id = $1", [$draft->id]);
        $this->assertSqlState('55P03', $change);
        pg_query($saving, 'commit');
        pg_close($saving);
        $this->assertSqlState('23514', $change);
    }

    /** Two processes wait at the same lock, and then go on together. */
    private function assertOnlyOneSucceeds(string $operation, string $first, string $second, ?array $actors = null): void
    {
        $administrator = $this->admin;
        $gate = $this->lockFamily();
        $processes = array_map(function (User $actor) use ($operation, $first, $second) {
            $this->admin = $actor;

            return $this->startProcess($operation, $first, $second);
        }, $actors ?? [$administrator, $administrator]);
        $this->admin = $administrator;
        $this->commit($gate, 2);

        $outcomes = array_map($this->outcome(...), $processes);
        sort($outcomes);
        $this->assertSame(['done', 'refused'], $outcomes, $operation);
    }

    private function lockFamily()
    {
        $connection = $this->connect();
        pg_query_params($connection, 'select 1 from families where id = $1 for update', [$this->family->id]);

        return $connection;
    }

    private function commit($connection, int $waiting): void
    {
        $this->waitUntilBlocked($waiting);
        pg_query($connection, 'commit');
        pg_close($connection);
    }
}
