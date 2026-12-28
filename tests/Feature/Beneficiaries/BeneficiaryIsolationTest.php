<?php

namespace Tests\Feature\Beneficiaries;

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Models\FamilyMember;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Row-level security and constraints, using plain queries as the runtime role. */
class BeneficiaryIsolationTest extends BeneficiariesTestCase
{
    private const TABLES = ['families', 'beneficiaries', 'family_members', 'beneficiary_contacts'];

    private const CHECK_VIOLATION = '23514';

    /** @var array<string, string> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['A' => $this->tenantA, 'B' => $this->tenantB] as $key => $tenant) {
            $this->ids["family{$key}"] = $this->family('F1', "{$key}1", $tenant)->id;
            $this->ids["person{$key}"] = $this->beneficiary('P1', "{$key}1", $tenant)->id;
            $this->ids["branch{$key}"] = $this->branches["{$key}1"];

            $this->withDatabaseTenant($tenant, function () use ($key, $tenant) {
                DB::table('family_members')->insert($this->membership($tenant->id, "family{$key}", "person{$key}"));
                DB::table('beneficiary_contacts')->insert($this->contact($tenant->id, "person{$key}"));
            });
        }
    }

    public function test_rows_are_visible_only_to_their_tenant(): void
    {
        foreach ([$this->tenantA, $this->tenantB] as $tenant) {
            $this->withDatabaseTenant($tenant, function () use ($tenant) {
                foreach (self::TABLES as $table) {
                    $this->assertSame([$tenant->id], DB::table($table)->pluck('tenant_id')->all(), $table);
                }
            });
        }
    }

    public function test_everything_is_closed_without_a_tenant(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }

        $this->assertSame(0, Family::count() + Beneficiary::count() + FamilyMember::count());
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => DB::table('families')->insert($this->familyRow($this->tenantA->id, 'branchA')));
    }

    public function test_another_tenants_rows_cannot_be_written(): void
    {
        $b = $this->tenantB->id;
        $rows = [
            'families' => $this->familyRow($b, 'branchB'),
            'beneficiaries' => $this->personRow($b, 'branchB'),
            'family_members' => $this->membership($b, 'familyB', 'personB'),
            'beneficiary_contacts' => $this->contact($b, 'personB'),
        ];

        foreach ($rows as $table => $row) {
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table($table)->insert($row)));
            $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame(
                0, DB::table($table)->where('tenant_id', $b)->update(['notes' => 'changed']), $table,
            ));
        }

        $this->withDatabaseTenant($this->tenantA, fn () => $this->assertSame(0, DB::table('beneficiary_contacts')->where('tenant_id', $b)->delete()));
        $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('families')->update(['tenant_id' => $b])));
    }

    #[DataProvider('crossTenantReferences')]
    public function test_references_to_another_tenant_are_rejected(string $table, array $keys): void
    {
        $a = $this->tenantA->id;
        $row = match ($table) {
            'families' => $this->familyRow($a, ...$keys),
            'beneficiaries' => $this->personRow($a, ...$keys),
            'family_members' => [...$this->membership($a, ...$keys), 'ended_at' => '2024-01-02'],
            'beneficiary_contacts' => $this->contact($a, ...$keys),
        };

        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table($table)->insert($row)));
    }

    public static function crossTenantReferences(): array
    {
        return [
            'branch of a family' => ['families', ['branchB']],
            'branch of a beneficiary' => ['beneficiaries', ['branchB']],
            'family of a membership' => ['family_members', ['familyB', 'personA']],
            'beneficiary of a membership' => ['family_members', ['familyA', 'personB']],
            'beneficiary of a contact' => ['beneficiary_contacts', ['personB']],
        ];
    }

    public function test_history_cannot_be_deleted_or_rewritten(): void
    {
        $statements = [
            'delete from families', 'delete from beneficiaries', 'delete from family_members', 'truncate family_members',
            "update family_members set started_at = '2020-01-01'",
            'update family_members set beneficiary_id = beneficiary_id',
            'update family_members set family_id = family_id',
        ];

        foreach ($statements as $statement) {
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::statement($statement)));
        }

        $this->withDatabaseTenant($this->tenantA, function () {
            $this->assertSame(1, DB::table('family_members')->update(['ended_at' => '2024-06-01']));
            // Ended: no longer reachable for changes, including reopening it.
            $this->assertSame(0, DB::table('family_members')->update(['ended_at' => null]));
            $this->assertSame(0, DB::table('family_members')->update(['notes' => 'changed']));
            $this->assertSame('2024-06-01', DB::table('family_members')->value('ended_at'));
        });
    }

    public function test_postgresql_allows_one_active_membership_and_any_number_of_ended_ones(): void
    {
        $second = $this->family('F2')->id;
        $row = ['tenant_id' => $this->tenantA->id, 'family_id' => $second, 'beneficiary_id' => $this->ids['personA'], 'branch_id' => $this->ids['branchA'], 'started_at' => '2024-01-01'];

        $this->assertSqlState(self::UNIQUE_VIOLATION, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('family_members')->insert($row)));

        $this->withDatabaseTenant($this->tenantA, function () use ($row) {
            DB::table('family_members')->insert([...$row, 'ended_at' => '2024-02-01']);
            DB::table('family_members')->insert([...$row, 'ended_at' => '2024-03-01']);
            $this->assertSame(3, DB::table('family_members')->count());
        });
    }

    public function test_postgresql_keeps_a_family_and_its_active_members_in_one_branch(): void
    {
        $here = $this->branches['A1'];
        $there = $this->branches['A2'];
        $row = ['tenant_id' => $this->tenantA->id, 'started_at' => '2024-01-01'];
        $personThere = $this->beneficiary('P2', 'A2')->id;
        $personHere = $this->beneficiary('P3')->id;
        // As someone who may move them, so that only the constraints refuse.
        $inTenant = fn (callable $callback) => fn () => $this->withDatabaseTenant($this->tenantA, function () use ($callback) {
            $this->presentSignIn($this->admin);

            return $callback();
        });

        // Whichever branch the membership claims, one side does not match.
        foreach ([[$personThere, $here], [$personThere, $there], [$personHere, $there]] as [$person, $branch]) {
            $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, $inTenant(fn () => DB::table('family_members')
                ->insert([...$row, 'family_id' => $this->ids['familyA'], 'beneficiary_id' => $person, 'branch_id' => $branch])));
        }

        // Neither side can leave alone, not even by postponing the check.
        foreach (['families', 'beneficiaries', 'family_members'] as $table) {
            $move = fn () => DB::table($table)->where('branch_id', $here)->update(['branch_id' => $there]);
            $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, $inTenant($move));

            try {
                $inTenant(function () use ($move) {
                    DB::statement('SET CONSTRAINTS ALL DEFERRED');
                    $this->assertGreaterThan(0, $move());
                })();
                $this->fail("Moving only {$table} was committed.");
            } catch (PDOException $e) {
                // Raised by the commit itself, so it is not a QueryException.
                $this->assertSame(self::FOREIGN_KEY_VIOLATION, $e->getCode());
            }
        }

        // Once ended, a membership holds no one back and keeps its branch.
        $inTenant(function () use ($there, $here) {
            DB::table('family_members')->update(['ended_at' => '2024-06-01']);
            DB::table('families')->update(['branch_id' => $there]);
            $this->assertSame($here, DB::table('family_members')->value('branch_id'));
        })();
    }

    public function test_postgresql_allows_one_active_head(): void
    {
        $second = $this->beneficiary('P2')->id;
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('family_members')->update(['is_head' => true]));

        $this->assertSqlState(self::UNIQUE_VIOLATION, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('family_members')->insert([
            'tenant_id' => $this->tenantA->id, 'family_id' => $this->ids['familyA'], 'beneficiary_id' => $second, 'branch_id' => $this->ids['branchA'], 'started_at' => '2024-01-01', 'is_head' => true,
        ])));
    }

    public function test_codes_and_national_ids_are_unique_within_a_tenant_only(): void
    {
        // Both tenants already use F1 and P1.
        $this->assertSqlState(self::UNIQUE_VIOLATION, fn () => $this->family('F1'));
        $this->assertSqlState(self::UNIQUE_VIOLATION, fn () => $this->beneficiary('P1'));

        $this->beneficiary('P2', attributes: ['national_id' => self::NATIONAL_ID]);
        $this->beneficiary('P2', 'B1', $this->tenantB, ['national_id' => self::NATIONAL_ID]);
        $this->beneficiary('P3');
        $this->beneficiary('P4');
        $this->assertSqlState(self::UNIQUE_VIOLATION, fn () => $this->beneficiary('P5', attributes: ['national_id' => self::NATIONAL_ID]));
    }

    public function test_invalid_values_are_rejected(): void
    {
        $changes = [
            ['families', ['status' => 'deleted']],
            ['beneficiaries', ['gender' => 'x']],
            ['beneficiaries', ['monthly_income' => -1]],
            ['beneficiaries', ['national_id' => '']],
            ['family_members', ['ended_at' => '2023-12-31']],
            ['family_members', ['relationship' => 'neighbour']],
            ['family_members', ['is_head' => true, 'relationship' => 'child']],
            ['beneficiary_contacts', ['contact_type' => 'fax']],
        ];

        foreach ($changes as [$table, $change]) {
            $this->assertSqlState(self::CHECK_VIOLATION, fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table($table)->update($change)));
        }
    }

    private function familyRow(string $tenantId, string $branch): array
    {
        return ['tenant_id' => $tenantId, 'branch_id' => $this->ids[$branch], 'family_code' => 'X', 'name' => 'X'];
    }

    private function personRow(string $tenantId, string $branch): array
    {
        return ['tenant_id' => $tenantId, 'branch_id' => $this->ids[$branch], 'beneficiary_code' => 'X', 'full_name' => 'X'];
    }

    private function membership(string $tenantId, string $family, string $person): array
    {
        return ['tenant_id' => $tenantId, 'family_id' => $this->ids[$family], 'beneficiary_id' => $this->ids[$person], 'started_at' => '2024-01-01',
            'branch_id' => $this->branches[$tenantId === $this->tenantA->id ? 'A1' : 'B1']];
    }

    private function contact(string $tenantId, string $person): array
    {
        return ['tenant_id' => $tenantId, 'beneficiary_id' => $this->ids[$person], 'contact_type' => 'mobile', 'contact_value' => '01000000000'];
    }
}
