<?php

namespace Tests\Feature\Beneficiaries;

use Illuminate\Support\Facades\DB;
use Tests\Feature\RunsConcurrently;

/** Truly simultaneous attempts to put one beneficiary in two families. */
class MembershipConcurrencyTest extends BeneficiariesTestCase
{
    use RunsConcurrently;

    public function test_postgresql_refuses_the_second_of_two_open_transactions(): void
    {
        $person = $this->beneficiary('P1');
        $connections = [];

        foreach (['F1', 'F2'] as $code) {
            $connections[] = [$this->connect(), $this->family($code)];
        }

        $insert = fn ($connection, string $familyId) => pg_send_query_params(
            $connection,
            'insert into family_members (tenant_id, family_id, beneficiary_id, branch_id, started_at) values ($1, $2, $3, $4, current_date)',
            [$this->tenantA->id, $familyId, $person->id, $this->branches['A1']],
        );

        [[$one, $first], [$two, $second]] = $connections;
        $insert($one, $first->id);
        $this->assertSame('', (string) pg_result_error_field(pg_get_result($one), PGSQL_DIAG_SQLSTATE));

        // The second insert waits, because the first is not committed yet.
        $insert($two, $second->id);
        $this->waitUntilBlocked(1);
        pg_query($one, 'commit');

        $this->assertSame(self::UNIQUE_VIOLATION, pg_result_error_field(pg_get_result($two), PGSQL_DIAG_SQLSTATE));
        pg_query($two, 'rollback');
        pg_close($one);
        pg_close($two);

        $this->assertSame([$first->id], $this->activeFamilies());
    }

    public function test_simultaneous_requests_assign_once_and_refuse_politely(): void
    {
        $person = $this->beneficiary('P1');
        $families = [$this->family('F1'), $this->family('F2')];

        // Holding the row makes both processes reach the same point before either continues.
        $gate = $this->connect();
        pg_query_params($gate, 'select 1 from beneficiaries where id = $1 for update', [$person->id]);

        $processes = array_map(fn ($family) => $this->startProcess('assign', $family->id, $person->id), $families);

        $this->waitUntilBlocked(2);
        pg_query($gate, 'commit');
        pg_close($gate);

        $outcomes = array_map($this->outcome(...), $processes);
        sort($outcomes);

        $this->assertSame(['done', 'refused'], $outcomes);
        $this->assertCount(1, $this->activeFamilies());
    }

    public function test_someone_leaving_the_family_cannot_become_its_head_at_the_same_time(): void
    {
        $person = $this->beneficiary('P1');
        $family = $this->family('F1');
        $this->assign($family, $person);

        $leaving = $this->connect();
        // Today for the organization, which can already be tomorrow for PostgreSQL.
        pg_query($leaving, 'update family_members set ended_at = started_at');
        $process = $this->startProcess('head', $family->id, $person->id);
        $this->waitUntilBlocked(1);
        pg_query($leaving, 'commit');
        pg_close($leaving);

        $this->assertSame('refused', $this->outcome($process));
    }

    public function test_someone_being_moved_to_another_branch_cannot_join_a_family_at_the_same_time(): void
    {
        $person = $this->beneficiary('P1');
        $family = $this->family('F1');

        $moving = $this->connectAs($this->admin);
        pg_query_params($moving, 'update beneficiaries set branch_id = $1', [$this->branches['A2']]);
        $process = $this->startProcess('assign', $family->id, $person->id);
        $this->waitUntilBlocked(1);
        pg_query($moving, 'commit');
        pg_close($moving);

        $this->assertSame('refused', $this->outcome($process));
        $this->assertSame([], $this->activeFamilies());
    }

    public function test_a_family_cannot_move_without_someone_who_is_joining_at_the_same_time(): void
    {
        $family = $this->family('F1');
        $this->assign($family, $this->beneficiary('P1'));
        $joining = $this->beneficiary('P2');

        $connection = $this->connect();
        pg_query_params($connection, 'insert into family_members (tenant_id, family_id, beneficiary_id, branch_id, started_at) values ($1, $2, $3, $4, current_date)',
            [$this->tenantA->id, $family->id, $joining->id, $this->branches['A1']]);
        $process = $this->startProcess('move', $family->id, $this->branches['A2']);
        $this->waitUntilBlocked(1);
        pg_query($connection, 'commit');
        pg_close($connection);

        $this->assertSame('refused', $this->outcome($process));
        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame(
            [$this->branches['A1']], DB::table('beneficiaries')->distinct()->pluck('branch_id')->all(),
        ));
    }

    private function activeFamilies(): array
    {
        return $this->withDatabaseTenant($this->tenantA, fn () => DB::table('family_members')->whereNull('ended_at')->pluck('family_id')->all());
    }
}
