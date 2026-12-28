<?php

namespace Tests\Feature\Identity;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\SignIns;
use App\Domain\Tenancy\Models\Branch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/** Complete requests: tenant, session, active user, permission and branch together. */
class AuthenticationTest extends IdentityTestCase
{
    private const A = 'http://charity-a.charity.test';

    private const B = 'http://charity-b.charity.test';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createUser($this->tenantA, 'user@a.test', ['branches.view'], ['A1']);

        Route::middleware(['web', 'tenant', 'auth', 'signed-in'])->group(function () {
            Route::get('/probe/branches/{branch}', fn (Branch $branch) => $branch->code)->middleware('can:branches.view,branch');
            Route::get('/probe/users', fn () => 'ok')->middleware('can:users.view');
        });
        Route::get('/probe/no-tenant', fn () => 'ok')->middleware(['web', 'auth']);
    }

    public function test_a_user_can_sign_in_and_out(): void
    {
        $this->login(self::A, ' User@A.test')->assertNoContent();

        $response = $this->request(self::A.'/me')->assertOk()->assertJson([
            'id' => $this->user->id, 'permissions' => ['branches.view'],
            'organization_wide_access' => false, 'branch_ids' => [$this->branches['A1']],
        ]);
        $this->assertStringNotContainsString('password', $response->getContent());
        $this->asTenant($this->tenantA, fn () => $this->assertNotNull($this->user->fresh()->last_login_at));

        $this->postJson(self::A.'/logout')->assertNoContent();
        $this->request(self::A.'/me')->assertUnauthorized();
    }

    public function test_failed_sign_ins_look_the_same(): void
    {
        $this->createUser($this->tenantA, 'inactive@a.test', [], [], ['is_active' => false]);
        $this->securityLog->clear();

        $answers = [
            $this->login(self::A, 'user@a.test', 'wrong password')->assertUnprocessable()->getContent(),
            $this->login(self::A, 'nobody@a.test')->assertUnprocessable()->getContent(),
            $this->login(self::A, 'inactive@a.test')->assertUnprocessable()->getContent(),
            // A real user, on another charity's subdomain.
            $this->login(self::B, 'user@a.test')->assertUnprocessable()->getContent(),
        ];

        $this->assertCount(1, array_unique($answers));
        $this->assertGuest();
        $this->assertCount(4, $this->securityLog->getRecords());
        $this->assertStringNotContainsString('user@a.test', json_encode($this->securityLog->getRecords()));
    }

    public function test_the_same_email_in_two_tenants_is_two_identities(): void
    {
        $other = $this->createUser($this->tenantB, 'user@a.test', [], [], ['password' => 'a different password']);

        $this->login(self::B, 'user@a.test')->assertUnprocessable();
        $this->login(self::B, 'user@a.test', 'a different password')->assertNoContent();
        $this->request(self::B.'/me')->assertJson(['id' => $other->id]);
    }

    public function test_the_client_cannot_choose_the_tenant(): void
    {
        $this->postJson(self::B.'/login?tenant_id='.$this->tenantA->id, [
            'email' => 'user@a.test', 'password' => self::PASSWORD, 'tenant_id' => $this->tenantA->id,
        ], ['X-Tenant-ID' => $this->tenantA->id])->assertUnprocessable();
    }

    public function test_a_session_does_not_work_on_another_tenant(): void
    {
        $this->login(self::A)->assertNoContent();

        // The test client replays the session everywhere, as a copied cookie would.
        $this->request(self::B.'/me')->assertUnauthorized();
        $this->request(self::A.'/me')->assertOk();
    }

    public function test_the_session_id_changes_at_sign_in(): void
    {
        $this->request(self::A.'/me');
        $before = session()->getId();

        $this->login(self::A)->assertNoContent();

        $this->assertNotSame($before, session()->getId());
    }

    public function test_deactivation_ends_an_open_session(): void
    {
        $this->login(self::A)->assertNoContent();
        $this->request(self::A.'/me')->assertOk();

        $this->prepare($this->tenantA, fn () => User::whereKey($this->user->id)->update(['is_active' => false]));

        $this->request(self::A.'/me')->assertUnauthorized();
    }

    public function test_a_password_change_ends_open_sessions(): void
    {
        $this->login(self::A)->assertNoContent();
        $this->request(self::A.'/me')->assertOk();

        $this->prepare($this->tenantA, fn () => $this->app->make(SignIns::class)->setPassword($this->user, 'a brand new password'));

        $this->request(self::A.'/me')->assertUnauthorized();
    }

    public function test_repeated_failures_are_throttled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->login(self::A, 'user@a.test', 'wrong password')->assertUnprocessable();
        }

        $this->login(self::A)->assertTooManyRequests();
        $this->login(self::A, 'admin@a.test')->assertNoContent();
    }

    public function test_a_request_needs_permission_and_branch(): void
    {
        $url = fn (string $code) => self::A.'/probe/branches/'.$this->branches[$code];

        $this->request($url('A1'))->assertUnauthorized();
        $this->login(self::A)->assertNoContent();

        $this->request($url('A1'))->assertOk()->assertSee('A1');
        $this->request($url('A2'))->assertForbidden();
        // Another tenant's record does not exist, whatever its ID.
        $this->request($url('B1'))->assertNotFound();
        $this->request(self::A.'/probe/users')->assertForbidden();
    }

    public function test_permission_changes_apply_to_the_next_request(): void
    {
        $url = self::A.'/probe/branches/'.$this->branches['A1'];

        $this->login(self::A)->assertNoContent();
        $this->request($url)->assertOk();

        $this->prepare($this->tenantA, fn () => DB::table('user_roles')->where('user_id', $this->user->id)->delete());

        $this->request($url)->assertForbidden();
    }

    public function test_an_inactive_tenant_closes_its_sessions(): void
    {
        $this->login(self::A)->assertNoContent();
        $this->owner()->table('tenants')->where('id', $this->tenantA->id)->update(['status' => 'suspended']);

        $this->request(self::A.'/me')->assertForbidden();
    }

    public function test_a_route_without_a_tenant_never_authenticates(): void
    {
        $this->login(self::A)->assertNoContent();

        $this->request(self::A.'/probe/no-tenant')->assertUnauthorized();
        $this->request('http://charity.test/me')->assertNotFound();
    }

    private function login(string $host, string $email = 'user@a.test', string $password = self::PASSWORD)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson($host.'/login', ['email' => $email, 'password' => $password]);
    }

    /** Each real request starts with no user in memory, so the user must come from the session. */
    private function request(string $url)
    {
        $this->app['auth']->forgetGuards();

        return $this->getJson($url);
    }
}
