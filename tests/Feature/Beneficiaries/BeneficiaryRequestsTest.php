<?php

namespace Tests\Feature\Beneficiaries;

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Identity\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Families, beneficiaries and contacts through the real routes. */
class BeneficiaryRequestsTest extends BeneficiariesTestCase
{
    private const FAMILY_PERMISSIONS = ['families.view', 'families.create', 'families.update', 'families.archive', 'families.manage_members'];

    private const PERSON_PERMISSIONS = ['beneficiaries.view', 'beneficiaries.create', 'beneficiaries.update', 'beneficiaries.archive'];

    private const CONTACT_PERMISSIONS = ['beneficiary_contacts.view', 'beneficiary_contacts.manage'];

    /** Every permission except sensitive fields, in branch A1. */
    private User $worker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->worker = $this->createUser($this->tenantA, 'worker@a.test', [
            ...self::FAMILY_PERMISSIONS, ...self::PERSON_PERMISSIONS, ...self::CONTACT_PERMISSIONS,
        ], ['A1']);
    }

    public function test_a_family_can_be_created_changed_archived_and_restored(): void
    {
        $this->securityLog->clear();
        $id = $this->send($this->worker, 'POST', '/families', [
            'branch_id' => $this->branches['A1'], 'family_code' => 'F-1', 'name' => 'Example', 'city' => 'Cairo',
            'tenant_id' => $this->tenantB->id, 'status' => 'archived',
        ])->assertCreated()->assertJson(['status' => 'active'])->json('id');

        $this->send($this->worker, 'PATCH', "/families/{$id}", ['name' => 'Renamed', 'status' => 'inactive'])
            ->assertOk()->assertJson(['name' => 'Renamed', 'status' => 'inactive', 'city' => 'Cairo']);
        $this->send($this->worker, 'POST', "/families/{$id}/archive")->assertOk()->assertJson(['status' => 'archived']);
        $this->send($this->worker, 'PATCH', "/families/{$id}", ['name' => 'X'])->assertUnprocessable();
        $this->send($this->worker, 'POST', "/families/{$id}/restore")->assertOk()->assertJson(['status' => 'active']);
        $this->send($this->worker, 'GET', "/families/{$id}")->assertOk()->assertJson(['active_members_count' => 0])->assertJsonMissing(['tenant_id' => $this->tenantA->id]);

        $this->assertSame(['family.created', 'family.updated', 'family.archived', 'family.restored'], $this->loggedEvents());
        $this->assertSame(['name', 'status'], $this->securityLog->getRecords()[1]->context['fields']);
    }

    public function test_an_independent_beneficiary_needs_only_a_code_name_and_branch(): void
    {
        $id = $this->send($this->worker, 'POST', '/beneficiaries', [
            'branch_id' => $this->branches['A1'], 'beneficiary_code' => 'P-1', 'full_name' => 'Example Person',
        ])->assertCreated()->json('id');

        $this->send($this->worker, 'GET', "/beneficiaries/{$id}")->assertOk()->assertJson(['active_membership' => null]);
        $this->send($this->worker, 'PATCH', "/beneficiaries/{$id}", ['occupation' => 'Tailor', 'full_name' => 'New Name'])->assertOk();
        $this->send($this->worker, 'POST', "/beneficiaries/{$id}/archive")->assertOk()->assertJson(['status' => 'archived']);
        $this->send($this->worker, 'POST', "/beneficiaries/{$id}/restore")->assertOk();
    }

    public function test_input_is_validated(): void
    {
        $this->beneficiary('P-1', attributes: ['national_id' => self::NATIONAL_ID]);
        $this->family('F-1');
        $branch = ['branch_id' => $this->branches['A1']];
        $person = [...$branch, 'beneficiary_code' => 'P-2', 'full_name' => 'Example'];

        foreach ([
            ['branch_id' => null], ['full_name' => ''], ['beneficiary_code' => 'P-1'], ['national_id' => self::NATIONAL_ID],
            ['national_id' => '12345'], ['national_id' => '29013010000001'], ['date_of_birth' => '2999-01-01'],
            ['date_of_birth' => 'yesterday'], ['monthly_income' => -5], ['gender' => 'x'], ['marital_status' => 'x'],
        ] as $change) {
            $this->send($this->admin, 'POST', '/beneficiaries', [...$person, ...$change])
                ->assertUnprocessable()->assertJsonValidationErrors(array_key_first($change));
        }

        $this->send($this->admin, 'POST', '/families', [...$branch, 'family_code' => 'F-1', 'name' => 'X'])->assertJsonValidationErrors('family_code');
        $this->send($this->admin, 'POST', '/families', [...$branch, 'family_code' => 'F-2'])->assertJsonValidationErrors('name');
    }

    public function test_national_ids_are_normalized_and_the_format_is_configurable(): void
    {
        $person = ['branch_id' => $this->branches['A1'], 'full_name' => 'Example'];

        $this->send($this->admin, 'POST', '/beneficiaries', [...$person, 'beneficiary_code' => 'P-1', 'national_id' => '٢٩٠٠١٠١ ٠٠٠٠٠٠١'])
            ->assertCreated()->assertJson(['national_id' => self::NATIONAL_ID]);
        $this->send($this->admin, 'POST', '/beneficiaries', [...$person, 'beneficiary_code' => 'P-2', 'national_id' => self::NATIONAL_ID])
            ->assertJsonValidationErrors('national_id');

        config(['beneficiaries.national_id_country' => '']);
        $this->send($this->admin, 'POST', '/beneficiaries', [...$person, 'beneficiary_code' => 'P-3', 'national_id' => '0012345'])
            ->assertCreated()->assertJson(['national_id' => '0012345']);
    }

    public function test_sensitive_fields_need_their_own_permission(): void
    {
        $sensitive = ['national_id' => self::NATIONAL_ID, 'monthly_income' => '1500.00', 'health_notes' => 'Private note'];
        $person = $this->beneficiary('P-1', attributes: $sensitive);
        $path = "/beneficiaries/{$person->id}";

        $this->send($this->admin, 'GET', $path)->assertOk()->assertJson($sensitive);

        $responses = [
            $this->send($this->worker, 'GET', $path)->assertOk(),
            $this->send($this->worker, 'PATCH', $path, ['city' => 'Giza'])->assertOk(),
            $this->send($this->worker, 'GET', '/beneficiaries')->assertOk(),
            // Lists leave them out even for those who may see them.
            $this->send($this->admin, 'GET', '/beneficiaries')->assertOk(),
        ];

        foreach ($responses as $response) {
            foreach ([...array_keys($sensitive), ...array_values($sensitive)] as $secret) {
                $this->assertStringNotContainsString($secret, $response->getContent());
            }
        }

        foreach (array_keys($sensitive) as $field) {
            $this->send($this->worker, 'PATCH', $path, [$field => null])->assertForbidden();
        }

        $this->send($this->worker, 'POST', '/beneficiaries', [
            'branch_id' => $this->branches['A1'], 'beneficiary_code' => 'P-2', 'full_name' => 'X', 'national_id' => '29001010000002',
        ])->assertForbidden();
        $this->send($this->worker, 'POST', '/beneficiaries/lookup', ['national_id' => self::NATIONAL_ID])->assertForbidden();
        $this->send($this->admin, 'POST', '/beneficiaries/lookup', ['national_id' => self::NATIONAL_ID])->assertOk()->assertJsonPath('data.0.id', $person->id);
        $this->send($this->admin, 'POST', '/beneficiaries/lookup', ['national_id' => '29001010000009'])->assertOk()->assertJsonPath('total', 0);
    }

    public function test_sensitive_values_never_reach_the_logs(): void
    {
        $person = $this->beneficiary('P-1');
        $this->securityLog->clear();
        $this->send($this->admin, 'PATCH', "/beneficiaries/{$person->id}", ['national_id' => self::NATIONAL_ID, 'health_notes' => 'Private note', 'full_name' => 'Secret Name'])->assertOk();

        $text = json_encode($this->securityLog->getRecords());
        $this->assertStringContainsString('national_id', $text);
        $this->assertStringNotContainsString(self::NATIONAL_ID, $text);
        $this->assertStringNotContainsString('Private note', $text);
        $this->assertStringNotContainsString('Secret Name', $text);

        // A database error carries the values in its message.
        Log::spy();
        try {
            $this->beneficiary('P-2', attributes: ['national_id' => self::NATIONAL_ID]);
            $this->fail('The duplicate was accepted.');
        } catch (QueryException $e) {
            $this->assertStringContainsString(self::NATIONAL_ID, $e->getMessage());
            $this->app->make(ExceptionHandler::class)->report($e);
        }

        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => ! str_contains($message.json_encode($context), self::NATIONAL_ID)
            && $context['sqlstate'] === self::UNIQUE_VIOLATION);
    }

    public function test_records_outside_the_users_branches_are_closed(): void
    {
        $family = $this->family('F-2', 'A2');
        $person = $this->beneficiary('P-2', 'A2');
        $own = $this->beneficiary('P-1');

        foreach (["/families/{$family->id}", "/beneficiaries/{$person->id}"] as $path) {
            $this->send($this->worker, 'GET', $path)->assertForbidden();
            $this->send($this->worker, 'PATCH', $path, ['city' => 'X'])->assertForbidden();
            $this->send($this->worker, 'POST', "{$path}/archive")->assertForbidden();
            $this->send($this->worker, 'GET', "{$path}/membership-history")->assertForbidden();
        }

        $this->send($this->worker, 'GET', "/beneficiaries/{$person->id}/contacts")->assertForbidden();
        $this->send($this->worker, 'GET', '/families')->assertOk()->assertJsonPath('total', 0);
        $this->send($this->worker, 'GET', '/beneficiaries?branch_id='.$this->branches['A2'])->assertOk()->assertJsonPath('total', 0);

        // Creating in, or moving to, a branch that is out of reach or another tenant's.
        foreach (['A2', 'B1'] as $branch) {
            $this->send($this->worker, 'POST', '/families', ['branch_id' => $this->branches[$branch], 'family_code' => 'F-3', 'name' => 'X'])->assertForbidden();
            $this->send($this->worker, 'PATCH', "/beneficiaries/{$own->id}", ['branch_id' => $this->branches[$branch]])->assertForbidden();
        }
        $this->send($this->admin, 'POST', '/families', ['branch_id' => $this->branches['B1'], 'family_code' => 'F-3', 'name' => 'X'])->assertForbidden();
    }

    public function test_another_tenants_records_do_not_exist(): void
    {
        $family = $this->family('F-1', 'B1', $this->tenantB);
        $person = $this->beneficiary('P-1', 'B1', $this->tenantB, ['national_id' => self::NATIONAL_ID]);
        $own = $this->beneficiary('P-9');

        $this->send($this->admin, 'GET', "/families/{$family->id}")->assertNotFound();
        $this->send($this->admin, 'PATCH', "/beneficiaries/{$person->id}", ['city' => 'X'])->assertNotFound();
        $this->send($this->admin, 'POST', "/beneficiaries/{$own->id}/transfer", ['family_id' => $family->id])->assertNotFound();
        $this->send($this->admin, 'GET', '/beneficiaries/not-a-uuid')->assertNotFound();
        $this->send($this->admin, 'POST', '/beneficiaries/lookup', ['national_id' => self::NATIONAL_ID])->assertJsonPath('total', 0);
        $this->send($this->admin, 'GET', '/families')->assertJsonPath('total', 0);
    }

    public function test_every_route_needs_its_permission(): void
    {
        $family = $this->family('F-1');
        $person = $this->beneficiary('P-1');
        $other = $this->beneficiary('P-2');
        $this->assign($family, $person);
        $membership = $this->asTenant($this->tenantA, fn () => $person->activeMembership->id);
        $contact = $this->send($this->admin, 'POST', "/beneficiaries/{$person->id}/contacts", ['contact_type' => 'mobile', 'contact_value' => '01000000000'])->json('id');
        $new = ['branch_id' => $this->branches['A1'], 'family_code' => 'F-9', 'name' => 'X', 'beneficiary_code' => 'P-9', 'full_name' => 'X'];

        // Reaches everything, but holds an unrelated permission only.
        $nobody = $this->createUser($this->tenantA, 'nobody@a.test', ['reports.view'], [], ['organization_wide_access' => true]);
        $routes = [
            ['GET', '/families'], ['POST', '/families', $new], ['GET', "/families/{$family->id}"], ['PATCH', "/families/{$family->id}", ['name' => 'X']],
            ['POST', "/families/{$family->id}/move", ['branch_id' => $this->branches['A2']]], ['POST', "/families/{$family->id}/archive"], ['POST', "/families/{$family->id}/restore"],
            ['GET', '/beneficiaries'], ['POST', '/beneficiaries', $new], ['POST', '/beneficiaries/lookup', ['national_id' => '1']],
            ['GET', "/beneficiaries/{$person->id}"], ['PATCH', "/beneficiaries/{$person->id}", ['city' => 'X']],
            ['POST', "/beneficiaries/{$person->id}/archive"], ['POST', "/beneficiaries/{$person->id}/restore"],
            ['GET', "/families/{$family->id}/members"], ['GET', "/families/{$family->id}/membership-history"],
            ['GET', "/beneficiaries/{$person->id}/membership-history"],
            ['POST', "/families/{$family->id}/members", ['beneficiary_id' => $other->id]],
            ['PATCH', "/families/{$family->id}/members/{$membership}", ['notes' => 'X']],
            ['PUT', "/families/{$family->id}/head", ['beneficiary_id' => $person->id]],
            ['POST', "/beneficiaries/{$person->id}/end-membership"], ['POST', "/beneficiaries/{$other->id}/transfer", ['family_id' => $family->id]],
            ['GET', "/beneficiaries/{$person->id}/contacts"], ['POST', "/beneficiaries/{$person->id}/contacts", ['contact_type' => 'other', 'contact_value' => 'X']],
            ['PATCH', "/beneficiaries/{$person->id}/contacts/{$contact}", ['notes' => 'X']], ['DELETE', "/beneficiaries/{$person->id}/contacts/{$contact}"],
        ];

        $registered = collect(app('router')->getRoutes())->filter(fn ($route) => Str::startsWith($route->uri(), ['families', 'beneficiaries']));
        $this->assertCount($registered->count(), $routes, 'A route is missing from this test.');

        foreach ($routes as $route) {
            $this->send($nobody, ...$route)->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        foreach ($routes as [$method, $path]) {
            $this->json($method, 'http://charity-a.charity.test'.$path)->assertUnauthorized();
        }
    }

    public function test_lists_can_be_filtered_and_paged(): void
    {
        $family = $this->family('F-1', attributes: ['city' => 'Cairo']);
        $this->family('F-2', attributes: ['city' => 'Giza', 'status' => 'inactive']);
        $member = $this->beneficiary('P-1', attributes: ['full_name' => 'أحمد Example']);
        $this->beneficiary('P-2', attributes: ['full_name' => '100% Example']);
        $this->beneficiary('P-3', 'A2');
        $this->assign($family, $member);

        $codes = fn (string $path) => collect($this->send($this->admin, 'GET', $path)->assertOk()->json('data'))->map(fn ($r) => $r['family_code'] ?? $r['beneficiary_code'])->all();

        $this->assertSame(['F-1'], $codes('/families?city=Cairo'));
        $this->assertSame(['F-2'], $codes('/families?status=inactive'));
        $this->assertSame(['F-2'], $codes('/families?code=F-2'));
        $this->assertSame(['F-1', 'F-2'], $codes('/families?name=family'));
        $this->assertSame(['P-1'], $codes('/beneficiaries?name='.urlencode('أحمد')));
        $this->assertSame(['P-2'], $codes('/beneficiaries?name='.urlencode('%')));
        $this->assertSame(['P-1'], $codes('/beneficiaries?membership=member'));
        $this->assertSame(['P-2', 'P-3'], $codes('/beneficiaries?membership=independent'));
        $this->assertSame(['P-3'], $codes('/beneficiaries?branch_id='.$this->branches['A2']));

        $this->send($this->admin, 'GET', '/beneficiaries?per_page=2&page=2')->assertJsonPath('total', 3)->assertJsonCount(1, 'data');
        $this->send($this->admin, 'GET', '/beneficiaries?per_page=1000')->assertUnprocessable();
    }

    public function test_memberships_can_be_managed_through_the_routes(): void
    {
        [$first, $second] = [$this->family('F-1'), $this->family('F-2')];
        [$person, $spouse] = [$this->beneficiary('P-1'), $this->beneficiary('P-2')];

        $this->send($this->worker, 'POST', "/families/{$first->id}/members", ['beneficiary_id' => $person->id, 'is_head' => true])->assertCreated();
        $id = $this->send($this->worker, 'POST', "/families/{$first->id}/members", ['beneficiary_id' => $spouse->id, 'relationship' => 'spouse'])->assertCreated()->json('id');
        $this->send($this->worker, 'POST', "/families/{$second->id}/members", ['beneficiary_id' => $person->id])->assertJsonValidationErrors('beneficiary_id');
        $this->send($this->worker, 'PATCH', "/families/{$first->id}/members/{$id}", ['notes' => 'Note'])->assertOk()->assertJson(['notes' => 'Note']);
        // A membership of another family is not found under this one.
        $this->send($this->worker, 'PATCH', "/families/{$second->id}/members/{$id}", ['notes' => 'X'])->assertNotFound();
        $this->send($this->worker, 'PUT', "/families/{$first->id}/head", ['beneficiary_id' => $spouse->id])->assertNoContent();
        $this->send($this->worker, 'GET', "/families/{$first->id}/members")->assertJsonCount(2)->assertJsonPath('0.beneficiary.beneficiary_code', 'P-2');

        $this->send($this->worker, 'POST', "/beneficiaries/{$person->id}/transfer", ['family_id' => $second->id])->assertCreated();
        $this->send($this->worker, 'GET', "/families/{$first->id}/members")->assertJsonCount(1);
        $this->send($this->worker, 'GET', "/families/{$first->id}/membership-history")->assertJsonCount(2);
        $this->send($this->worker, 'GET', "/beneficiaries/{$person->id}/membership-history")->assertJsonCount(2);

        $this->send($this->worker, 'PATCH', "/families/{$second->id}", ['branch_id' => $this->branches['A1']])->assertOk();
        $this->send($this->worker, 'POST', "/families/{$second->id}/move", ['branch_id' => $this->branches['A2']])->assertForbidden();
        $this->send($this->admin, 'POST', "/families/{$second->id}/move", ['branch_id' => $this->branches['A2']])->assertOk()->assertJson(['branch_id' => $this->branches['A2']]);
        $this->send($this->admin, 'POST', "/families/{$second->id}/move", ['branch_id' => $this->branches['A1']])->assertOk();

        $this->send($this->worker, 'POST', "/beneficiaries/{$person->id}/end-membership")->assertOk();
        $this->send($this->worker, 'GET', "/beneficiaries/{$person->id}")->assertJson(['active_membership' => null]);
    }

    public function test_history_does_not_name_people_or_families_in_other_branches(): void
    {
        $family = $this->family('F-1');
        $person = $this->beneficiary('P-1', attributes: ['full_name' => 'Moved Away']);
        $this->assign($family, $person);
        $this->send($this->worker, 'GET', "/families/{$family->id}/membership-history")->assertJsonPath('0.beneficiary.full_name', 'Moved Away');

        $this->send($this->admin, 'POST', "/beneficiaries/{$person->id}/end-membership")->assertOk();
        $this->send($this->admin, 'PATCH', "/beneficiaries/{$person->id}", ['branch_id' => $this->branches['A2']])->assertOk();

        $this->send($this->worker, 'GET', "/families/{$family->id}/membership-history")->assertJsonCount(1)->assertJsonPath('0.beneficiary', null);

        $colleague = $this->createUser($this->tenantA, 'colleague@a.test', ['families.view', 'beneficiaries.view'], ['A2']);
        $this->send($colleague, 'GET', "/beneficiaries/{$person->id}/membership-history")->assertJsonCount(1)->assertJsonPath('0.family', null);
    }

    public function test_contacts(): void
    {
        $person = $this->beneficiary('P-1');
        $relative = $this->beneficiary('P-2');
        $path = "/beneficiaries/{$person->id}/contacts";
        $phone = ['contact_type' => 'mobile', 'contact_value' => '٠١٠٠٠٠٠٠٠٠٠', 'is_primary' => true];

        $this->send($this->worker, 'GET', $path)->assertOk()->assertExactJson([]);
        $first = $this->send($this->worker, 'POST', $path, $phone)->assertCreated()->assertJson(['contact_value' => '01000000000'])->json('id');
        // The household phone, shared by a relative and repeated.
        $this->send($this->worker, 'POST', "/beneficiaries/{$relative->id}/contacts", $phone)->assertCreated();

        $second = $this->send($this->worker, 'POST', $path, ['contact_type' => 'email', 'contact_value' => 'person@example.test', 'is_primary' => true])->assertCreated()->json('id');
        $this->send($this->worker, 'GET', $path)->assertJsonCount(2)->assertJsonPath('0.id', $second)->assertJsonPath('1.is_primary', false);
        $this->send($this->worker, 'PATCH', "{$path}/{$first}", ['is_primary' => true])->assertOk();
        $this->send($this->worker, 'GET', $path)->assertJsonPath('0.id', $first)->assertJsonPath('1.is_primary', false);

        foreach ([['contact_type' => 'mobile', 'contact_value' => 'none'], ['contact_type' => 'email', 'contact_value' => 'none'], ['contact_type' => 'fax', 'contact_value' => '1'], ['contact_type' => 'other']] as $invalid) {
            $this->send($this->worker, 'POST', $path, $invalid)->assertUnprocessable();
        }
        // The value that stays must suit the new type.
        $this->send($this->worker, 'PATCH', "{$path}/{$second}", ['contact_type' => 'phone'])->assertJsonValidationErrors('contact_value');

        $this->send($this->worker, 'PATCH', "/beneficiaries/{$relative->id}/contacts/{$first}", ['notes' => 'X'])->assertNotFound();
        $this->send($this->worker, 'DELETE', "{$path}/{$first}")->assertNoContent();
        $this->send($this->worker, 'GET', $path)->assertJsonCount(1);
        $this->assertStringNotContainsString('01000000000', json_encode($this->securityLog->getRecords()));
    }

    public function test_viewing_beneficiaries_does_not_include_their_contacts(): void
    {
        $viewer = $this->createUser($this->tenantA, 'viewer@a.test', ['beneficiaries.view'], ['A1']);
        $person = $this->beneficiary('P-1');

        $this->send($viewer, 'GET', "/beneficiaries/{$person->id}")->assertOk();
        $this->send($viewer, 'GET', "/beneficiaries/{$person->id}/contacts")->assertForbidden();
    }

    public function test_privileged_fields_cannot_be_mass_assigned(): void
    {
        foreach ([Family::class, Beneficiary::class] as $model) {
            $record = new $model(['tenant_id' => $this->tenantB->id, 'branch_id' => $this->branches['A1'], 'status' => 'archived']);
            $this->assertNull($record->tenant_id);
            $this->assertNull($record->branch_id);
            $this->assertFalse($record->isArchived());
        }
    }

    public function test_a_code_taken_after_validation_is_reported_as_invalid(): void
    {
        $taken = false;
        Family::creating(function (Family $family) use (&$taken) {
            if (! $taken) {
                $taken = true;
                DB::table('families')->insert(['tenant_id' => $family->tenant_id, 'branch_id' => $family->branch_id, 'family_code' => $family->family_code, 'name' => 'First']);
            }
        });

        try {
            $this->send($this->admin, 'POST', '/families', ['branch_id' => $this->branches['A1'], 'family_code' => 'F-1', 'name' => 'Second'])
                ->assertUnprocessable()->assertJsonValidationErrors('family_code');
        } finally {
            Family::flushEventListeners();
            Family::clearBootedModels();
        }
    }
}
