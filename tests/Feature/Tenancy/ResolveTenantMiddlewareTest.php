<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Required test 10, and the request side of tests 8 and 9. */
class ResolveTenantMiddlewareTest extends TenancyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['web', 'tenant'])->group(function () {
            Route::get('/probe/branches', fn () => Branch::orderBy('code')->pluck('code'));
            Route::get('/probe/branches/{branch}', fn (Branch $branch) => $branch->code);
            Route::get('/probe/create/{outcome}', function (string $outcome) {
                Branch::create(['code' => 'NEW', 'name' => 'New']);

                return match ($outcome) {
                    'succeed' => 'ok',
                    'throw' => throw new RuntimeException('failure'),
                    'abort' => abort(422),
                    'error-response' => response('error', 500),
                };
            });
        });

        Route::get('/probe/unscoped', fn () => [
            'tenant' => app(TenantContext::class)->id(),
            'branches' => DB::table('branches')->count(),
        ]);
    }

    public function test_the_subdomain_selects_the_tenant(): void
    {
        $this->getJson('http://charity-a.charity.test/probe/branches')->assertOk()->assertExactJson(['A1', 'A2']);
        $this->getJson('http://CHARITY-B.charity.test/probe/branches')->assertOk()->assertExactJson(['B1']);
    }

    public function test_sequential_requests_do_not_share_a_tenant(): void
    {
        $this->getJson('http://charity-a.charity.test/probe/branches')->assertExactJson(['A1', 'A2']);
        $this->getJson('http://charity-b.charity.test/probe/branches')->assertExactJson(['B1']);
        $this->getJson('http://charity.test/probe/unscoped')->assertExactJson(['tenant' => null, 'branches' => 0]);
        $this->assertNoTenantContext();
    }

    #[DataProvider('unresolvableHosts')]
    public function test_hosts_without_a_tenant_are_rejected(string $host): void
    {
        $this->getJson("http://{$host}/probe/branches")->assertNotFound();
        $this->assertNoTenantContext();
    }

    public static function unresolvableHosts(): array
    {
        return [
            'base domain' => ['charity.test'],
            'unknown tenant' => ['unknown.charity.test'],
            'nested subdomain' => ['x.charity-a.charity.test'],
            'other domain' => ['charity-a.example.test'],
            'lookalike domain' => ['charity-a.evilcharity.test'],
            'base domain as prefix' => ['charity-a.charity.test.evil.test'],
        ];
    }

    public function test_nothing_resolves_without_a_configured_base_domain(): void
    {
        config(['tenancy.base_domain' => null]);

        $this->getJson('http://charity-a.charity.test/probe/branches')->assertNotFound();
    }

    public function test_inactive_and_suspended_tenants_are_rejected(): void
    {
        foreach (['inactive', 'suspended'] as $status) {
            $this->createTenant($status, ['status' => $status]);

            $this->getJson("http://{$status}.charity.test/probe/branches")->assertForbidden();
            $this->assertNoTenantContext();
        }
    }

    public function test_tenant_ids_supplied_by_the_client_are_ignored(): void
    {
        $headers = [
            'X-Tenant-ID' => $this->tenantB->id,
            'X-Forwarded-Host' => 'charity-b.charity.test',
        ];

        $this->getJson("http://charity-a.charity.test/probe/branches?tenant_id={$this->tenantB->id}", $headers)
            ->assertOk()
            ->assertExactJson(['A1', 'A2']);
    }

    public function test_a_user_of_another_tenant_is_rejected(): void
    {
        $url = 'http://charity-a.charity.test/probe/branches';

        $this->actingAs(new GenericUser(['id' => 1, 'tenant_id' => $this->tenantA->id]))->getJson($url)->assertOk();
        $this->actingAs(new GenericUser(['id' => 2, 'tenant_id' => $this->tenantB->id]))->getJson($url)->assertForbidden();
        $this->actingAs(new GenericUser(['id' => 3, 'tenant_id' => null]))->getJson($url)->assertForbidden();
        $this->assertNoTenantContext();
    }

    public function test_route_model_binding_runs_inside_the_tenant(): void
    {
        $this->getJson("http://charity-a.charity.test/probe/branches/{$this->branches['A1']}")->assertOk()->assertSee('A1');
        $this->getJson("http://charity-a.charity.test/probe/branches/{$this->branches['B1']}")->assertNotFound();
    }

    public function test_successful_requests_are_committed(): void
    {
        $this->getJson('http://charity-a.charity.test/probe/create/succeed')->assertOk();

        $this->assertSame(['A1', 'A2', 'NEW'], $this->branchCodesOf($this->tenantA));
    }

    #[DataProvider('failures')]
    public function test_failed_requests_are_rolled_back(string $outcome, int $status): void
    {
        $this->getJson("http://charity-a.charity.test/probe/create/{$outcome}")->assertStatus($status);

        $this->assertNoTenantContext();
        $this->assertSame(['A1', 'A2'], $this->branchCodesOf($this->tenantA));
    }

    public static function failures(): array
    {
        return [
            'exception' => ['throw', 500],
            'abort' => ['abort', 422],
            'server error response' => ['error-response', 500],
        ];
    }
}
