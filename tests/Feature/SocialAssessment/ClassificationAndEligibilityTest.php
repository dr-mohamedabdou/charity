<?php

namespace Tests\Feature\SocialAssessment;

use App\Domain\Beneficiaries\Services\FamilyService;
use App\Domain\SocialAssessment\Models\ClassificationAssignment;
use App\Domain\SocialAssessment\Models\EligibilityDecision;
use App\Domain\SocialAssessment\Services\AssistanceTypeService;
use App\Domain\SocialAssessment\Services\ClassificationAssignmentService;
use App\Domain\SocialAssessment\Services\ClassificationService;
use RuntimeException;

class ClassificationAndEligibilityTest extends SocialAssessmentTestCase
{
    public function test_a_new_classification_ends_the_old_one_in_its_category(): void
    {
        [$high, $low, $special] = [$this->classification('high'), $this->classification('low'), $this->classification('special', 'Circumstances')];
        $first = $this->classify($high, ['effective_from' => '2026-01-01']);
        $this->classify($special, ['effective_from' => '2026-01-01']);
        $this->securityLog->clear();

        $this->classify($low, ['effective_from' => '2026-03-01']);

        $this->assertSame([['high', '2026-01-01', '2026-03-01'], ['low', '2026-03-01', null], ['special', '2026-01-01', null]], $this->history());
        $this->assertSame($first->id, $this->securityLog->getRecords()[0]->context['replaced_assignment_id']);
        $this->assertInvalid('classification_id', fn () => $this->classify($low));
        $this->assertInvalid('effective_from', fn () => $this->classify($high, ['effective_from' => '2026-02-01']));
        $this->assertInvalid('effective_from', fn () => $this->classify($high, ['effective_from' => '2026-06-16']));
        $this->assertInvalid('reason', fn () => $this->classify($high, ['reason' => '']));
    }

    public function test_a_failed_replacement_changes_nothing(): void
    {
        $this->classify($this->classification('high'));
        $low = $this->classification('low');

        ClassificationAssignment::creating(fn () => throw new RuntimeException('failure'));
        try {
            $this->classify($low);
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException) {
        } finally {
            ClassificationAssignment::flushEventListeners();
            ClassificationAssignment::clearBootedModels();
        }

        $this->assertSame([['high', '2026-06-15', null]], $this->history());
    }

    public function test_a_classification_can_end_without_another(): void
    {
        $high = $this->classification('high');
        $assignment = $this->classify($high, ['effective_from' => '2026-02-01']);
        $end = fn (array $attributes) => $this->inA(ClassificationAssignmentService::class, 'end', $attributes, $assignment);

        $this->assertInvalid('end_reason', fn () => $end([]));
        $this->assertInvalid('effective_to', fn () => $end(['end_reason' => 'x', 'effective_to' => '2026-01-31']));
        $end(['end_reason' => 'Invented', 'effective_to' => '2026-05-01']);
        $this->assertInvalid('effective_to', fn () => $end(['end_reason' => 'x']));

        $this->assertInvalid('effective_from', fn () => $this->classify($high, ['effective_from' => '2026-04-30']));
        $this->classify($high, ['effective_from' => '2026-05-01']);
        $this->assertCount(2, $this->history());
    }

    public function test_changing_a_definition_leaves_history_as_it_was(): void
    {
        $high = $this->classification('high');
        $assignment = $this->classify($high);

        $this->inA(ClassificationService::class, 'update', ['name' => 'Renamed', 'is_active' => false], $high);

        $this->asTenant($this->tenantA, fn () => $this->assertSame('Class high', $assignment->fresh()->classification_name));
        $this->assertInvalid('classification_id', fn () => $this->classify($high, ['beneficiary_id' => $this->person->id]));
        $this->assertInvalid('category', fn () => $this->inA(ClassificationService::class, 'update', ['category' => 'x'], $high));
        $this->assertSame('Priority', $this->classification('mid', 'priority')->category);
        $this->assertInvalid('code', fn () => $this->classification('high'));
    }

    public function test_every_eligibility_decision_is_kept(): void
    {
        [$food, $medical] = [$this->supportType('food'), $this->supportType('medical')];
        $assessment = $this->complete($this->startAssessment());

        $this->decide($food, 'eligible', ['effective_from' => '2026-01-01', 'expires_at' => '2026-12-31', 'social_assessment_id' => $assessment->id]);
        $this->decide($medical, 'ineligible');
        $this->decide($food, 'suspended', ['effective_from' => '2026-03-01']);
        $this->decide($food, 'eligible', ['effective_from' => '2026-04-01', 'decided_on' => '2026-03-28']);
        $this->decide($food, 'ineligible');

        $list = fn (string $query) => $this->send($this->admin, 'GET', "/eligibility-decisions?assistance_type_id={$food->id}{$query}")->assertOk();
        $this->assertSame([1 => 'eligible', 'suspended', 'eligible', 'ineligible'],
            collect($list('')->json('data'))->sortBy('decision_number')->pluck('status', 'decision_number')->all());
        $list('&current=1')->assertJsonPath('total', 1)->assertJsonPath('data.0.decision_number', 4);
    }

    public function test_renaming_a_type_of_support_leaves_earlier_decisions_as_they_were(): void
    {
        $food = $this->supportType('food');
        $this->decide($food, 'eligible');
        $this->inA(AssistanceTypeService::class, 'update', ['name' => 'Renamed'], $food);
        $this->decide($food, 'ineligible');

        $names = collect($this->send($this->admin, 'GET', '/eligibility-decisions')->json('data'))->pluck('assistance_type_name', 'decision_number');
        $this->assertSame([1 => 'Support food', 2 => 'Renamed'], $names->sortKeys()->all());
    }

    public function test_eligibility_dates_and_transitions_are_checked(): void
    {
        $food = $this->supportType('food');

        $this->assertInvalid('status', fn () => $this->decide($food, 'suspended'));
        $this->assertInvalid('status', fn () => $this->decide($food, 'pending'));
        $this->assertInvalid('rationale', fn () => $this->decide($food, 'eligible', ['rationale' => '']));
        $this->assertInvalid('effective_from', fn () => $this->decide($food, 'eligible', ['effective_from' => '2026-06-16']));
        $this->assertInvalid('decided_on', fn () => $this->decide($food, 'eligible', ['decided_on' => '2026-06-16']));
        $this->assertInvalid('expires_at', fn () => $this->decide($food, 'eligible', ['expires_at' => '2026-06-14']));

        $this->decide($food, 'eligible', ['effective_from' => '2026-01-01', 'expires_at' => '2026-03-31']);
        $this->assertInvalid('effective_from', fn () => $this->decide($food, 'ineligible', ['effective_from' => '2025-12-31']));
        $this->assertInvalid('status', fn () => $this->decide($food, 'suspended', ['effective_from' => '2026-04-01']));
        $this->decide($food, 'suspended', ['effective_from' => '2026-03-31']);
        $this->assertInvalid('status', fn () => $this->decide($food, 'suspended'));
    }

    public function test_an_expired_decision_is_not_current(): void
    {
        $this->decide($this->supportType('food'), 'eligible', ['expires_at' => '2026-06-20']);
        $current = fn () => $this->send($this->admin, 'GET', '/eligibility-decisions?current=1')->json('total');

        $this->travelTo('2026-06-20 12:00:00');
        $this->assertSame(1, $current());
        $this->travelTo('2026-06-21 12:00:00');
        $this->assertSame(0, $current());
    }

    public function test_eligibility_needs_a_suitable_type_and_a_completed_assessment_of_the_subject(): void
    {
        $food = $this->supportType('food');
        $families = $this->supportType('rent', ['applies_to' => 'family']);
        $draft = $this->startAssessment();
        $person = ['beneficiary_id' => $this->person->id];

        $this->assertInvalid('assistance_type_id', fn () => $this->decide($families, 'eligible', $person));
        $this->assertInvalid('social_assessment_id', fn () => $this->decide($food, 'eligible', ['social_assessment_id' => $draft->id]));
        $this->complete($draft);
        $this->assertInvalid('social_assessment_id', fn () => $this->decide($food, 'eligible', ['social_assessment_id' => $draft->id, ...$person]));

        $this->inA(AssistanceTypeService::class, 'update', ['is_active' => false], $food);
        $this->assertInvalid('assistance_type_id', fn () => $this->decide($food, 'eligible'));
    }

    public function test_the_case_history_moves_with_the_family_and_remembers_its_branch(): void
    {
        $permissions = ['social_assessments.view', 'social_assessments.view_sensitive', 'social_assessments.complete', 'classifications.view', 'eligibility.view'];
        $old = $this->createUser($this->tenantA, 'old@a.test', $permissions, ['A1']);
        $new = $this->createUser($this->tenantA, 'new@a.test', $permissions, ['A2']);
        $done = $this->complete($this->startAssessment());
        $draft = $this->startAssessment();
        $this->classify($this->classification('high'));
        $this->decide($this->supportType('food'), 'eligible');

        $this->asTenant($this->tenantA, fn () => $this->app->make(FamilyService::class)->moveToBranch($this->admin, $this->family, ['branch_id' => $this->branches['A2']]));

        foreach (['/social-assessments' => 2, '/classification-assignments' => 1, '/eligibility-decisions' => 1] as $path => $count) {
            $this->send($old, 'GET', $path)->assertOk()->assertJsonPath('total', 0);
            $this->send($new, 'GET', $path)->assertOk()->assertJsonPath('total', $count)->assertJsonPath('data.0.branch_id', $this->branches['A1']);
        }
        $this->send($old, 'GET', "/social-assessments/{$done->id}")->assertForbidden();
        $this->send($new, 'GET', "/social-assessments/{$done->id}")->assertOk();

        // Work finished after the move belongs to the new branch.
        $this->assertSame($this->branches['A2'], $this->complete($draft, $new)->branch_id);
        $this->asTenant($this->tenantA, fn () => $this->assertSame($this->branches['A1'], EligibilityDecision::sole()->branch_id));
    }

    /** @return list<array{string, string, ?string}> Code, start and end, by code. */
    private function history(): array
    {
        return $this->asTenant($this->tenantA, fn () => ClassificationAssignment::about($this->family)->get()
            ->map(fn ($a) => [substr($a->classification_name, 6), $a->effective_from->toDateString(), $a->effective_to?->toDateString()])
            ->sort()->values()->all());
    }
}
