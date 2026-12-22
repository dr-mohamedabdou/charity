<?php

namespace Tests\Feature\Finance;

use App\Domain\Tenancy\Models\Tenant;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Row-level security, constraints and triggers, using plain queries as the runtime role. */
class FinanceIsolationTest extends FinanceTestCase
{
    private const CHECK = '23514';

    private const TABLES = ['financial_accounts', 'financial_account_assignments', 'financial_account_events', 'financial_categories', 'financial_transactions'];

    /** Rows of tenants A and B by table. */
    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->build($this->tenantA, 'A1', $this->admin->id);
        $this->b = $this->build($this->tenantB, 'B1', $this->createUser($this->tenantB, 'b@b.test')->id);
    }

    public function test_rows_are_visible_only_to_their_tenant(): void
    {
        foreach ([$this->tenantA, $this->tenantB] as $tenant) {
            $this->withDatabaseTenant($tenant, function () use ($tenant) {
                foreach ([...self::TABLES, 'financial_movements'] as $table) {
                    $this->assertSame([$tenant->id], DB::table($table)->distinct()->pluck('tenant_id')->all(), $table);
                }
            });
        }

        $this->withDatabaseTenant(null, function () {
            foreach ([...self::TABLES, 'financial_movements'] as $table) {
                $this->assertSame(0, DB::table($table)->count(), $table);
            }
        });
    }

    public function test_another_tenants_rows_cannot_be_written(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, $this->insert($table, $this->b[$table]));
        }
        $this->inA(fn () => $this->assertSame(0, DB::table('financial_accounts')->where('tenant_id', $this->tenantB->id)->update(['name' => 'x'])))();
        $this->inA(fn () => $this->assertSame(0, DB::table('financial_transactions')->where('tenant_id', $this->tenantB->id)->update(['amount' => 1])))();
    }

    public function test_every_reference_stays_inside_the_tenant(): void
    {
        $references = [];
        foreach (DB::select("select conrelid::regclass::text as source, pg_get_constraintdef(oid) as definition from pg_constraint where contype = 'f' and conrelid::regclass::text = any (?)",
            ['{'.implode(',', self::TABLES).'}']) as $key) {
            $this->assertSame(1, preg_match('/^FOREIGN KEY \((.+)\) REFERENCES (\w+)\((.+)\) ON DELETE RESTRICT$/', $key->definition, $parts), $key->definition);
            $this->assertStringStartsWith('tenant_id', $parts[1]);
            $this->assertStringStartsWith($parts[2] === 'tenants' ? 'id' : 'tenant_id, ', $parts[3]);
            $references[] = "{$key->source}: ".Str::after($parts[1], 'tenant_id')." > {$parts[2]}";
        }

        $expected = array_map(fn ($table) => "{$table}:  > tenants", self::TABLES);
        foreach ([
            'financial_accounts' => ['branch_id > branches', 'currency > tenants'],
            'financial_account_assignments' => ['financial_account_id > financial_accounts', 'user_id > users', 'assigned_by_user_id > users', 'ended_by_user_id > users'],
            'financial_account_events' => ['financial_account_id > financial_accounts', 'actor_user_id > users'],
            'financial_categories' => [],
            'financial_transactions' => ['source_account_id, currency > financial_accounts', 'destination_account_id, currency > financial_accounts', 'category_id, type > financial_categories',
                'branch_id > branches', 'recorded_by_user_id > users', 'posted_by_user_id > users', 'cancelled_by_user_id > users'],
        ] as $table => $keys) {
            array_push($expected, ...array_map(fn ($key) => "{$table}: , {$key}", $keys));
        }
        $this->assertEqualsCanonicalizing($expected, $references);
    }

    public function test_values_are_checked(): void
    {
        $account = $this->a['financial_accounts'];
        $income = $this->a['financial_transactions'];
        $other = $this->account('OTHER')->id;
        $expense = ['type' => 'expense', 'source_account_id' => $account['id'], 'destination_account_id' => null, 'category_id' => $this->category('expense')];
        $transfer = ['type' => 'transfer', 'source_account_id' => $account['id'], 'destination_account_id' => $other, 'category_id' => null];
        $opening = ['type' => 'opening_balance', 'category_id' => null];

        foreach ([
            [self::CHECK, 'financial_accounts', [...$account, 'type' => 'x']],
            [self::CHECK, 'financial_accounts', [...$account, 'bank_name' => 'x']],
            [self::CHECK, 'financial_accounts', [...$account, 'account_number' => 'x']],
            [self::CHECK, 'financial_accounts', [...$account, 'allows_overdraft' => true]],
            [self::CHECK, 'financial_accounts', [...$account, 'type' => 'e_wallet', 'bank_name' => 'x']],
            [self::CHECK, 'financial_accounts', [...$account, 'type' => 'e_wallet', 'allows_overdraft' => true]],
            [self::FOREIGN_KEY_VIOLATION, 'financial_accounts', [...$account, 'code' => 'x', 'currency' => 'USD']],
            [self::UNIQUE_VIOLATION, 'financial_accounts', $account],
            [self::UNIQUE_VIOLATION, 'financial_categories', $this->a['financial_categories']],
            [self::CHECK, 'financial_categories', [...$this->a['financial_categories'], 'direction' => 'x']],
            [self::UNIQUE_VIOLATION, 'financial_account_assignments', [...$this->a['financial_account_assignments'], 'is_custodian' => false]],
            [self::UNIQUE_VIOLATION, 'financial_account_assignments', [...$this->a['financial_account_assignments'], 'user_id' => $this->poster->id]],
            [self::CHECK, 'financial_account_events', [...$this->a['financial_account_events'], 'event' => 'x']],
            [self::CHECK, 'financial_account_events', [...$this->a['financial_account_events'], 'event' => 'deactivated']],
            [self::UNIQUE_VIOLATION, 'financial_transactions', $income],
            [self::CHECK, 'financial_transactions', ['amount' => 0]],
            [self::CHECK, 'financial_transactions', ['amount' => 'NaN']],
            [self::CHECK, 'financial_transactions', ['type' => 'x', 'category_id' => null]],
            [self::CHECK, 'financial_transactions', ['category_id' => null]],
            [self::CHECK, 'financial_transactions', ['source_account_id' => $other]],
            [self::CHECK, 'financial_transactions', [...$expense, 'destination_account_id' => $other]],
            [self::CHECK, 'financial_transactions', [...$expense, 'category_id' => null]],
            [self::CHECK, 'financial_transactions', [...$transfer, 'destination_account_id' => null]],
            [self::CHECK, 'financial_transactions', [...$transfer, 'source_account_id' => null]],
            [self::CHECK, 'financial_transactions', [...$transfer, 'destination_account_id' => $account['id']]],
            [self::CHECK, 'financial_transactions', [...$transfer, 'branch_id' => $this->branches['A1']]],
            [self::CHECK, 'financial_transactions', [...$opening, 'source_account_id' => $other]],
            [self::CHECK, 'financial_transactions', [...$opening, 'branch_id' => $this->branches['A1']]],
            [self::FOREIGN_KEY_VIOLATION, 'financial_transactions', [...$expense, 'category_id' => $income['category_id']]],
            [self::FOREIGN_KEY_VIOLATION, 'financial_transactions', ['currency' => 'USD']],
            [self::FOREIGN_KEY_VIOLATION, 'financial_transactions', [...$transfer, 'currency' => 'USD', 'source_account_id' => $account['id']]],
        ] as $i => [$state, $table, $row]) {
            $row = $table === 'financial_transactions' && $row !== $income ? [...$income, 'client_reference' => Str::uuid(), ...$row] : $row;
            try {
                $this->assertSqlState($state, $this->insert($table, $row));
            } catch (\Throwable $e) {
                $this->fail("Row {$i}: {$e->getMessage()}");
            }
        }
    }

    public function test_the_currency_cannot_change_under_an_account(): void
    {
        $change = fn (Tenant $tenant) => $this->owner()->table('tenants')->where('id', $tenant->id)->update(['currency_code' => 'USD']);
        $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, fn () => $change($this->tenantA));
        $this->assertSame(1, $change($this->createTenant('charity-new')));
    }

    public function test_history_cannot_be_rewritten(): void
    {
        $granted = fn (string $operation) => DB::table('information_schema.role_column_grants')->where('grantee', DB::getConfig('username'))->where('privilege_type', $operation)
            ->where('table_name', 'like', 'financial%')->orderBy('table_name')->orderBy('column_name')->get()->groupBy('table_name')->map(fn ($c) => $c->pluck('column_name')->implode(' '))->all();
        $this->assertSame([
            'financial_account_assignments' => 'ended_at ended_by_user_id',
            'financial_accounts' => 'account_number allows_overdraft bank_name is_active name updated_at',
            'financial_categories' => 'is_active name updated_at',
            'financial_transactions' => 'amount branch_id cancelled_at cancelled_by_user_id category_id description destination_account_id posted_at posted_by_user_id reference source_account_id status transaction_date transaction_number updated_at version',
        ], $granted('UPDATE'));
        $this->assertSame([], DB::table('information_schema.role_table_grants')->where('grantee', DB::getConfig('username'))
            ->where('table_name', 'like', 'financial%')->whereIn('privilege_type', ['DELETE', 'TRUNCATE'])->pluck('table_name')->all());

        foreach ([['financial_transactions', 'status', 'posted'], ['financial_transactions', 'transaction_number', 9], ['financial_transactions', 'posted_by_user_id', $this->poster->id],
            ['financial_transactions', 'created_at', '2020-01-01'], ['financial_account_events', 'created_at', '2020-01-01'], ['financial_account_assignments', 'ended_at', '2020-01-01']] as [$table, $column, $value]) {
            $this->assertSqlState(self::INSUFFICIENT_PRIVILEGE, $this->insert($table, [...$this->a[$table], $column => $value]));
        }

        $box = $this->account('H');
        $posted = $this->draft(null, $box, 5);
        $this->postDirectly($posted);
        $cancelled = $this->draft(null, $box, 5);
        $update = fn (string $id, array $values) => $this->inA(fn () => DB::table('financial_transactions')->where('id', $id)->update($values));
        $this->assertSame(1, $update($cancelled, ['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by_user_id' => $this->admin->id])());
        foreach ([$posted, $cancelled] as $id) {
            $this->assertSame(0, $update($id, ['amount' => 6])());
            $this->assertSame(0, $update($id, ['status' => 'draft', 'transaction_number' => null, 'posted_at' => null, 'posted_by_user_id' => null])());
        }

        // Nothing is edited in the act of posting, and a status comes with who and when.
        $draft = $this->draft(null, $box, 5);
        $posting = ['status' => 'posted', 'transaction_number' => 99, 'posted_at' => now(), 'posted_by_user_id' => $this->poster->id];
        foreach ([['amount' => 6], ['transaction_date' => '2026-06-09'], ['destination_account_id' => $this->account('I')->id], ['description' => 'x'], ['version' => 2], ['posted_at' => null], ['transaction_number' => null],
            ['cancelled_at' => now(), 'cancelled_by_user_id' => $this->admin->id], ['status' => 'x']] as $values) {
            $this->assertSqlState(self::CHECK, $update($draft, [...$posting, ...$values]));
        }
        $this->assertSqlState(self::CHECK, $update($draft, ['status' => 'cancelled']));
        $this->assertSqlState(self::UNIQUE_VIOLATION, $update($draft, [...$posting, 'transaction_number' => 1]));

        $this->inA(function () {
            $ended = fn () => DB::table('financial_account_assignments')->where('id', $this->a['financial_account_assignments']['id']);
            $this->assertSame(1, $ended()->update(['ended_at' => now(), 'ended_by_user_id' => $this->admin->id]));
            $this->assertSame(0, $ended()->update(['ended_at' => null, 'ended_by_user_id' => null]));
        })();
        $second = $this->assignTo($box, $this->poster);
        $this->assertSqlState(self::CHECK, $this->inA(fn () => DB::table('financial_account_assignments')->where('id', $second->id)->update(['ended_at' => now()])));
    }

    public function test_an_account_ends_only_when_it_is_empty_and_then_takes_nothing(): void
    {
        $box = $this->account('E');
        $end = $this->inA(fn () => DB::table('financial_accounts')->where('id', $box->id)->update(['is_active' => false]));
        $draft = $this->draft(null, $box, 5);
        $this->assertSqlState(self::CHECK, $end);
        $this->postDirectly($draft);
        $this->assertSqlState(self::CHECK, $end);
        $this->postDirectly($this->draft($box, null, 5));
        $this->assertSame(1, $end());
        $late = $this->draft(null, $box, 5);
        $this->assertSqlState(self::CHECK, fn () => $this->postDirectly($late));
    }

    public function test_income_and_expenses_belong_to_the_accounts_branch(): void
    {
        $branch = fn (string $id) => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_transactions')->where('id', $id)->value('branch_id'));
        $shared = $this->account('ORG', ['branch_id' => null]);
        $this->assertSame($this->branches['A1'], $branch($this->draft(null, $this->account('L'), 5, ['branch_id' => $this->branches['A2']])));
        $this->assertSame($this->branches['A2'], $branch($this->draft(null, $shared, 5, ['branch_id' => $this->branches['A2']])));
        $this->assertNull($branch($this->draft($shared, null, 5)));
    }

    public function test_the_functions_and_the_view_use_the_rights_of_the_caller(): void
    {
        $functions = DB::select("select proname, prosecdef, array_to_string(proconfig, ',') as settings from pg_proc
            where proname in ('prepare_financial_transaction', 'check_financial_posting', 'check_financial_account_end') order by proname");
        $this->assertCount(3, $functions);
        $this->assertSame('{security_invoker=true}', DB::table('pg_class')->where('relname', 'financial_movements')->value('reloptions'));
        foreach ($functions as $function) {
            $this->assertSame([false, 'search_path=public, pg_temp'], [$function->prosecdef, $function->settings], $function->proname);
        }
    }

    private function build(Tenant $tenant, string $branch, string $user): array
    {
        return $this->withDatabaseTenant($tenant, function () use ($tenant, $branch, $user) {
            $rows = [];
            $add = function (string $table, array $row) use (&$rows, $tenant): string {
                $rows[$table] = ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, ...$row];
                DB::table($table)->insert($rows[$table]);

                return $rows[$table]['id'];
            };
            $account = $add('financial_accounts', ['branch_id' => $this->branches[$branch], 'code' => 'FIXED', 'name' => 'n', 'type' => 'cashbox', 'currency' => 'EGP']);
            $add('financial_account_assignments', ['financial_account_id' => $account, 'user_id' => $user, 'is_custodian' => true, 'assigned_by_user_id' => $user]);
            $add('financial_account_events', ['financial_account_id' => $account, 'event' => 'created', 'actor_user_id' => $user]);
            $category = $add('financial_categories', ['code' => 'FIXED', 'name' => 'n', 'direction' => 'income']);
            $transaction = $add('financial_transactions', ['type' => 'income', 'transaction_date' => '2026-06-10', 'amount' => 5, 'currency' => 'EGP', 'source_account_id' => null,
                'destination_account_id' => $account, 'category_id' => $category, 'client_reference' => (string) Str::uuid(), 'recorded_by_user_id' => $user]);
            // Income may be posted by whoever received it.
            DB::table('financial_transactions')->where('id', $transaction)->update(['status' => 'posted', 'transaction_number' => 1, 'posted_by_user_id' => $user, 'posted_at' => now()]);

            return $rows;
        });
    }

    private function inA(Closure $callback): Closure
    {
        return fn () => $this->withDatabaseTenant($this->tenantA, $callback);
    }

    private function insert(string $table, array $row): Closure
    {
        return $this->inA(fn () => DB::table($table)->insert([...$row, 'id' => (string) Str::uuid()]));
    }
}
