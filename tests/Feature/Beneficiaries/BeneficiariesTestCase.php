<?php

namespace Tests\Feature\Beneficiaries;

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Models\FamilyMember;
use App\Domain\Beneficiaries\Services\FamilyMembershipService;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Identity\IdentityTestCase;

/** All people, numbers and addresses are invented. */
abstract class BeneficiariesTestCase extends IdentityTestCase
{
    protected const NATIONAL_ID = '29001010000001';

    /** Writes directly, without the services under test. */
    protected function family(string $code, string $branch = 'A1', ?Tenant $tenant = null, array $attributes = []): Family
    {
        return $this->asTenant($tenant ?? $this->tenantA, function () use ($code, $branch, $attributes) {
            $family = new Family(['family_code' => $code, 'name' => "Family {$code}"]);
            $family->forceFill(['branch_id' => $this->branches[$branch], ...$attributes])->save();

            return $family;
        });
    }

    protected function beneficiary(string $code, string $branch = 'A1', ?Tenant $tenant = null, array $attributes = []): Beneficiary
    {
        return $this->asTenant($tenant ?? $this->tenantA, function () use ($code, $branch, $attributes) {
            $beneficiary = new Beneficiary(['beneficiary_code' => $code, 'full_name' => "Person {$code}"]);
            $beneficiary->forceFill(['branch_id' => $this->branches[$branch], ...$attributes])->save();

            return $beneficiary;
        });
    }

    protected function assign(Family $family, Beneficiary $beneficiary, array $attributes = [], ?User $actor = null): FamilyMember
    {
        return $this->asTenant($this->tenantA, fn () => $this->memberships()->assign($actor ?? $this->admin, $family, $beneficiary, $attributes));
    }

    protected function memberships(): FamilyMembershipService
    {
        return $this->app->make(FamilyMembershipService::class);
    }

    protected function assertInvalid(string $field, callable $callback): void
    {
        try {
            $callback();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors(), json_encode($e->errors()));

            return;
        }

        $this->fail("Expected {$field} to be refused.");
    }

    protected function send(User $user, string $method, string $path, array $data = []): TestResponse
    {
        // Each user has their own session: auth.session refuses one that changes hands.
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->json($method, 'http://charity-a.charity.test'.$path, $data);
    }

    /** @return list<string> */
    protected function loggedEvents(): array
    {
        return array_map(fn ($record) => $record->message, $this->securityLog->getRecords());
    }
}
