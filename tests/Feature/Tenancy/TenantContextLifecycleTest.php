<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Tenancy\Exceptions\TenantContextViolation;
use App\Domain\Tenancy\Exceptions\TenantInactive;
use App\Domain\Tenancy\Exceptions\TenantNotResolved;
use App\Domain\Tenancy\Jobs\RunForTenant;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Required tests 8 and 9: cleanup, rollback and background jobs. */
class TenantContextLifecycleTest extends TenancyTestCase
{
    private function context(): TenantContext
    {
        return $this->app->make(TenantContext::class);
    }

    public function test_context_never_leaks_into_the_next_operation(): void
    {
        $backend = DB::scalar('select pg_backend_pid()');

        $a = $this->asTenant($this->tenantA, fn () => [$this->context()->id(), Branch::pluck('code')->sort()->values()->all()]);
        $this->assertFalse($this->context()->hasTenant());
        $this->assertNoTenantContext();

        $b = $this->asTenant($this->tenantB, fn () => [$this->context()->id(), Branch::pluck('code')->all()]);
        $this->assertFalse($this->context()->hasTenant());
        $this->assertNoTenantContext();

        $this->assertSame([$this->tenantA->id, ['A1', 'A2']], $a);
        $this->assertSame([$this->tenantB->id, ['B1']], $b);

        // The same physical connection served every step, as a pooled one would.
        $this->assertSame($backend, DB::scalar('select pg_backend_pid()'));
    }

    public function test_context_is_discarded_with_the_container_scope(): void
    {
        $this->context()->set($this->tenantA);

        // Laravel calls this between queued jobs and between long-running worker requests.
        $this->app->forgetScopedInstances();

        $this->assertFalse($this->context()->hasTenant());
    }

    public function test_an_exception_rolls_back_changes_and_clears_the_context(): void
    {
        try {
            $this->asTenant($this->tenantA, function () {
                Branch::create(['code' => 'A3', 'name' => 'Rolled back']);

                throw new RuntimeException('failure');
            });
            $this->fail('The exception was swallowed.');
        } catch (RuntimeException $e) {
            $this->assertSame('failure', $e->getMessage());
        }

        $this->assertFalse($this->context()->hasTenant());
        $this->assertNoTenantContext();
        $this->assertSame(['A1', 'A2'], $this->branchCodesOf($this->tenantA));
    }

    public function test_a_nested_rollback_keeps_the_tenant_and_the_outer_changes(): void
    {
        $this->asTenant($this->tenantA, function () {
            Branch::create(['code' => 'A3', 'name' => 'Kept']);

            try {
                DB::transaction(function () {
                    Branch::create(['code' => 'A4', 'name' => 'Rolled back']);

                    throw new RuntimeException;
                });
            } catch (RuntimeException) {
            }

            $this->assertSame(3, Branch::count());
        });

        $this->assertSame(['A1', 'A2', 'A3'], $this->branchCodesOf($this->tenantA));
    }

    public function test_context_can_be_reentered_only_for_the_same_tenant(): void
    {
        $this->asTenant($this->tenantA, function () {
            $this->asTenant($this->tenantA, fn () => $this->assertSame(2, Branch::count()));
            $this->assertSame($this->tenantA->id, $this->context()->id());
        });

        $this->expectException(TenantContextViolation::class);
        $this->asTenant($this->tenantA, fn () => $this->asTenant($this->tenantB, fn () => null));
    }

    public function test_context_cannot_start_inside_a_foreign_transaction(): void
    {
        // The setting would otherwise outlive the callback, until that transaction ended.
        $this->expectException(TenantContextViolation::class);

        DB::transaction(fn () => $this->asTenant($this->tenantA, fn () => null));
    }

    public function test_an_unbalanced_transaction_is_rolled_back(): void
    {
        try {
            $this->asTenant($this->tenantA, function () {
                Branch::create(['code' => 'A3', 'name' => 'Rolled back']);
                DB::beginTransaction();
            });
            $this->fail('The open transaction was not detected.');
        } catch (TenantContextViolation) {
        }

        $this->assertNoTenantContext();
        $this->assertSame(['A1', 'A2'], $this->branchCodesOf($this->tenantA));
    }

    public function test_after_commit_callbacks_run_without_a_tenant(): void
    {
        $seen = null;

        $this->asTenant($this->tenantA, function () use (&$seen) {
            DB::afterCommit(function () use (&$seen) {
                $seen = [$this->context()->hasTenant(), DB::table('branches')->count()];
            });
        });

        $this->assertSame([false, 0], $seen);
    }

    public function test_unknown_and_inactive_tenants_cannot_be_entered(): void
    {
        $inactive = $this->createTenant('inactive', ['status' => 'inactive']);

        foreach ([Str::uuid()->toString() => TenantNotResolved::class, $inactive->id => TenantInactive::class] as $id => $expected) {
            $tenant = (new Tenant)->forceFill(['id' => $id]);

            try {
                $this->asTenant($tenant, fn () => $this->fail('The callback must not run.'));
            } catch (TenantNotResolved|TenantInactive $e) {
                $this->assertInstanceOf($expected, $e);
            }

            $this->assertNoTenantContext();
        }
    }

    public function test_jobs_run_in_the_tenant_they_name(): void
    {
        CountBranchesJob::$seen = [];

        CountBranchesJob::dispatch($this->tenantA->id);
        CountBranchesJob::dispatch($this->tenantB->id);
        CountBranchesJob::dispatch(null);

        $this->assertSame([2, 1, 0], CountBranchesJob::$seen);
        $this->assertNoTenantContext();
    }
}

class CountBranchesJob implements ShouldQueue
{
    use Queueable;

    /** @var list<int> */
    public static array $seen = [];

    public function __construct(private readonly ?string $tenantId) {}

    public function middleware(): array
    {
        return $this->tenantId === null ? [] : [new RunForTenant($this->tenantId)];
    }

    public function handle(): void
    {
        self::$seen[] = DB::table('branches')->count();
    }
}
