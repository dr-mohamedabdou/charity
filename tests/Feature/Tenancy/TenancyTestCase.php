<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantSetting;
use App\Domain\Tenancy\TenantDatabaseContext;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Runs against real PostgreSQL as the restricted runtime role. The owner connection is
 * used only to migrate, reset and create tenants. Laravel's RefreshDatabase is avoided
 * because its wrapping transaction would hide leaks between tenant transactions.
 */
abstract class TenancyTestCase extends TestCase
{
    private static bool $migrated = false;

    protected Tenant $tenantA;

    protected Tenant $tenantB;

    /** @var array<string, string> Branch IDs by code. */
    protected array $branches = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['pgsql', 'pgsql_owner'] as $name) {
            if (! str_ends_with((string) DB::connection($name)->getDatabaseName(), '_test')) {
                throw new RuntimeException('Refusing to run: the test database name must end in "_test".');
            }
        }

        if (! self::$migrated) {
            $this->artisan('migrate:fresh', ['--database' => 'pgsql_owner'])->assertSuccessful();
            self::$migrated = true;
        }

        $this->owner()->statement('TRUNCATE tenants CASCADE');

        $this->tenantA = $this->createTenant('charity-a');
        $this->tenantB = $this->createTenant('charity-b');

        $this->asTenant($this->tenantA, function () {
            $this->branches['A1'] = Branch::create(['code' => 'A1', 'name' => 'Branch A1'])->id;
            $this->branches['A2'] = Branch::create(['code' => 'A2', 'name' => 'Branch A2'])->id;
            TenantSetting::store('theme', ['color' => 'green']);
        });

        $this->asTenant($this->tenantB, function () {
            $this->branches['B1'] = Branch::create(['code' => 'B1', 'name' => 'Branch B1'])->id;
            TenantSetting::store('theme', ['color' => 'blue']);
        });
    }

    protected function tearDown(): void
    {
        DB::disconnect('pgsql');
        DB::disconnect('pgsql_owner');
        DB::disconnect('pgsql_auth');

        parent::tearDown();
    }

    protected function owner(): Connection
    {
        return DB::connection('pgsql_owner');
    }

    protected function createTenant(string $slug, array $attributes = []): Tenant
    {
        return Tenant::on('pgsql_owner')->create(['name' => "Tenant {$slug}", 'slug' => $slug, ...$attributes]);
    }

    protected function asTenant(Tenant $tenant, Closure $callback): mixed
    {
        return $this->app->make(TenantDatabaseContext::class)->run($tenant->id, $callback);
    }

    /** Sets only the PostgreSQL side, so that row-level security is tested without the application layer. */
    protected function withDatabaseTenant(?Tenant $tenant, Closure $callback): mixed
    {
        return DB::transaction(function () use ($tenant, $callback) {
            if ($tenant !== null) {
                DB::select("select set_config('app.current_tenant_id', ?, true)", [$tenant->id]);
            }

            return $callback();
        });
    }

    protected function assertSqlState(string $state, Closure $callback): void
    {
        try {
            $callback();
        } catch (QueryException $e) {
            $this->assertSame($state, $e->getCode(), $e->getMessage());

            return;
        }

        $this->fail("Expected SQLSTATE {$state}, but the statement succeeded.");
    }

    protected function branchCodesOf(Tenant $tenant): array
    {
        return $this->withDatabaseTenant($tenant, fn () => DB::table('branches')->orderBy('code')->pluck('code')->all());
    }

    protected function assertNoTenantContext(): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame('', (string) DB::scalar("select current_setting('app.current_tenant_id', true)"));
        $this->assertSame(0, DB::table('branches')->count());
    }
}
