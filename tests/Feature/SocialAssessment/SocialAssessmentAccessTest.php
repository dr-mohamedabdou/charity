<?php

namespace Tests\Feature\SocialAssessment;

use App\Domain\Identity\PermissionCatalogue;
use App\Domain\SocialAssessment\Services\SocialAssessmentService;
use Illuminate\Support\Str;

/** Permissions, branches and privacy through the real routes. */
class SocialAssessmentAccessTest extends SocialAssessmentTestCase
{
    private const PREFIXES = ['social-assessments', 'assessment-criteria', 'classifications', 'classification-assignments', 'assistance-types', 'eligibility-decisions'];

    public function test_every_route_needs_its_permission(): void
    {
        [$routes, $permissions] = $this->routes();
        $registered = collect(app('router')->getRoutes())->filter(fn ($route) => in_array(Str::before($route->uri(), '/'), self::PREFIXES, true));
        $this->assertCount($registered->count(), $routes, 'A route is missing from this test.');

        // Everything this milestone does not define, including full access to the people concerned.
        $others = array_values(array_diff(array_keys(PermissionCatalogue::PERMISSIONS), $permissions));
        $outsider = $this->createUser($this->tenantA, 'outsider@a.test', $others, [], ['organization_wide_access' => true]);

        foreach ($routes as $route) {
            $this->send($outsider, ...$route)->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        foreach ($routes as [$method, $path]) {
            $this->json($method, 'http://charity-a.charity.test'.$path)->assertUnauthorized();
        }
    }

    public function test_records_outside_the_users_branches_are_closed(): void
    {
        [$routes, $permissions] = $this->routes();
        $user = $this->createUser($this->tenantA, 'user@a.test', $permissions, ['A2']);
        $wide = $this->createUser($this->tenantA, 'wide@a.test', $permissions, [], ['organization_wide_access' => true]);
        $lists = ['/social-assessments', '/classification-assignments', '/eligibility-decisions'];
        $definitions = ['/assessment-criteria', '/classifications', '/assistance-types'];

        foreach ($routes as [$method, $path, $data]) {
            $response = $this->send($user, $method, $path, $data);

            match (true) {
                $method === 'GET' && in_array($path, $lists, true) => $response->assertOk()->assertJsonPath('total', 0),
                // Definitions can be read, but only changed with organization-wide access.
                $method === 'GET' && Str::startsWith($path, $definitions) => $response->assertOk(),
                default => $response->assertForbidden(),
            };
        }

        foreach ($lists as $path) {
            $this->send($wide, 'GET', $path)->assertOk()->assertJsonPath('total', 1);
        }
        $this->send($wide, 'POST', '/classifications', ['code' => 'wide', 'category' => 'x', 'name' => 'x'])->assertCreated();
    }

    public function test_another_tenants_records_do_not_exist(): void
    {
        [$routes] = $this->routes();
        $administrator = $this->createAdministrator($this->tenantB, 'admin@b.test');
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        foreach ($routes as [$method, $path, $data]) {
            $response = $this->signedInAs($administrator)->json($method, 'http://charity-b.charity.test'.$path, $data);

            if (preg_match('/[0-9a-f-]{36}/', $path) || isset($data['family_id'])) {
                $response->assertNotFound();
            } elseif ($method === 'GET') {
                $this->assertSame([], $response->assertOk()->json('data') ?? $response->json());
            }
        }

        // The administrator's own family with tenant A's definitions.
        $own = $this->family('F1', 'B1', $this->tenantB);
        foreach ([['/classification-assignments', 'classification_id'], ['/eligibility-decisions', 'assistance_type_id']] as [$path, $field]) {
            $data = collect($routes)->first(fn ($route) => $route[0] === 'POST' && $route[1] === $path)[2];
            $this->signedInAs($administrator)->json('POST', 'http://charity-b.charity.test'.$path, [...$data, 'family_id' => $own->id])->assertJsonValidationErrors($field);
        }
    }

    public function test_the_content_of_assessments_needs_its_own_permission(): void
    {
        $this->criterion('story');
        $this->criterion('debt', ['data_type' => 'boolean', 'is_required' => true, 'weight' => 1, 'points_if_yes' => 87.65, 'points_if_no' => 0]);
        $assessment = $this->startAssessment();
        $this->inA(SocialAssessmentService::class, 'update', [
            'observations' => 'Secret one', 'results' => 'Secret two', 'notes' => 'Secret three', 'values' => ['story' => 'Secret four', 'debt' => true],
        ], $assessment);
        $clerk = $this->createUser($this->tenantA, 'clerk@a.test', [
            'social_assessments.view', 'social_assessments.create', 'social_assessments.update', 'social_assessments.complete',
            'families.view', 'beneficiaries.view', 'beneficiaries.view_sensitive',
        ], ['A1']);
        $path = "/social-assessments/{$assessment->id}";

        foreach (['observations' => 'x', 'results' => 'x', 'notes' => null, 'values' => ['story' => 'x']] as $field => $value) {
            $this->send($clerk, 'PATCH', $path, [$field => $value])->assertForbidden();
        }

        $responses = [
            $this->send($clerk, 'PATCH', $path, ['assessment_date' => '2026-06-01'])->assertOk(),
            $this->send($clerk, 'POST', "{$path}/complete")->assertOk(),
            $this->send($clerk, 'GET', $path)->assertOk(),
            $this->send($this->admin, 'GET', '/social-assessments')->assertOk(),
        ];
        foreach ($responses as $response) {
            foreach (['Secret', '87.65', 'values', 'total_score', 'observations'] as $secret) {
                $this->assertStringNotContainsString($secret, $response->getContent());
            }
        }

        $this->send($this->admin, 'GET', $path)->assertJson(['total_score' => '87.65', 'notes' => 'Secret three'])->assertJsonPath('values.1.answer', 'Secret four');
    }

    public function test_the_log_holds_no_reasons_answers_or_scores(): void
    {
        $this->criterion('story', ['name' => 'Secret question']);
        $assessment = $this->startAssessment();
        $this->answer($assessment, ['story' => 'Secret answer']);
        $this->complete($assessment);
        $this->classify($this->classification('high'), ['reason' => 'Secret reason']);
        $this->decide($this->supportType('food'), 'eligible', ['rationale' => 'Secret rationale']);

        $this->assertStringNotContainsString('Secret', json_encode($this->securityLog->getRecords()));
        foreach (['assessment_criterion.created', 'social_assessment.created', 'social_assessment.updated', 'social_assessment.completed', 'classification_assignment.started', 'eligibility.decided'] as $event) {
            $this->assertContains($event, $this->loggedEvents());
        }
    }

    public function test_a_researcher_can_work_a_case_through_the_routes(): void
    {
        $this->criterion('story');
        $researcher = $this->createUser($this->tenantA, 'researcher@a.test', [
            'social_assessments.view', 'social_assessments.create', 'social_assessments.update', 'social_assessments.complete', 'social_assessments.view_sensitive',
        ], ['A1']);

        $id = $this->send($researcher, 'POST', '/social-assessments', ['family_id' => $this->family->id])->assertCreated()
            ->assertJson(['status' => 'draft', 'branch_id' => $this->branches['A1']])->json('id');
        $this->send($researcher, 'PATCH', "/social-assessments/{$id}", ['observations' => 'Invented', 'values' => ['story' => 'Invented'], 'status' => 'completed'])
            ->assertOk()->assertJson(['status' => 'draft', 'observations' => 'Invented']);
        $this->send($researcher, 'POST', "/social-assessments/{$id}/complete")->assertOk()->assertJson(['status' => 'completed']);
        $this->send($researcher, 'GET', "/social-assessments?status=completed&family_id={$this->family->id}")->assertJsonPath('total', 1);
        $this->send($researcher, 'POST', '/social-assessments', [])->assertUnprocessable();
        $this->send($researcher, 'POST', '/social-assessments', ['family_id' => $this->family->id, 'beneficiary_id' => $this->person->id])->assertJsonValidationErrors('family_id');
    }

    /** @return array{list<array{string, string, array}>, list<string>} Every route with valid input, and the permissions they use. */
    private function routes(): array
    {
        $criterion = $this->criterion('story');
        $classification = $this->classification('high');
        $type = $this->supportType('food');
        $assessment = $this->startAssessment();
        $assignment = $this->classify($classification);
        $this->decide($type, 'eligible');
        $family = ['family_id' => $this->family->id];

        return [[
            ['GET', '/social-assessments', []], ['POST', '/social-assessments', $family], ['GET', "/social-assessments/{$assessment->id}", []],
            ['PATCH', "/social-assessments/{$assessment->id}", ['assessment_date' => '2026-01-01']],
            ['POST', "/social-assessments/{$assessment->id}/complete", []], ['POST', "/social-assessments/{$assessment->id}/cancel", []],
            ['GET', '/assessment-criteria', []], ['POST', '/assessment-criteria', ['code' => 'new', 'name' => 'n', 'data_type' => 'text']],
            ['PATCH', "/assessment-criteria/{$criterion->id}", ['name' => 'x']], ['GET', "/assessment-criteria/{$criterion->id}/versions", []],
            ['GET', '/classifications', []], ['POST', '/classifications', ['code' => 'new', 'category' => 'c', 'name' => 'n']],
            ['PATCH', "/classifications/{$classification->id}", ['name' => 'x']],
            ['GET', '/classification-assignments', []], ['POST', '/classification-assignments', [...$family, 'classification_id' => $classification->id, 'reason' => 'x']],
            ['POST', "/classification-assignments/{$assignment->id}/end", ['end_reason' => 'x']],
            ['GET', '/assistance-types', []], ['POST', '/assistance-types', ['code' => 'new', 'name' => 'n']], ['PATCH', "/assistance-types/{$type->id}", ['name' => 'x']],
            ['GET', '/eligibility-decisions', []], ['POST', '/eligibility-decisions', [...$family, 'assistance_type_id' => $type->id, 'status' => 'ineligible', 'rationale' => 'x']],
        ], array_values(array_filter(array_keys(PermissionCatalogue::PERMISSIONS), fn ($code) => Str::startsWith($code, [
            'social_assessments.', 'assessment_criteria.', 'classifications.', 'eligibility.', 'assistance_types.',
        ])))];
    }
}
