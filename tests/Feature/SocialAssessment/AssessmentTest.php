<?php

namespace Tests\Feature\SocialAssessment;

use App\Domain\SocialAssessment\Models\SocialAssessment;
use App\Domain\SocialAssessment\Services\AssessmentCriterionService;
use App\Domain\SocialAssessment\Services\SocialAssessmentService;

class AssessmentTest extends SocialAssessmentTestCase
{
    private const YES_NO = ['data_type' => 'boolean', 'is_required' => true, 'weight' => 1, 'points_if_yes' => 100, 'points_if_no' => 0];

    private const HOUSING = ['data_type' => 'select', 'is_required' => true, 'weight' => 3, 'options' => [
        ['code' => 'owned', 'label' => 'Owned', 'points' => 0], ['code' => 'rented', 'label' => 'Rented', 'points' => 50], ['code' => 'none', 'label' => 'None', 'points' => 100],
    ]];

    public function test_criteria_are_checked(): void
    {
        $this->criterion('used');

        foreach ([
            ['code', ['code' => 'used']], ['code', ['code' => 'with space']], ['data_type', ['data_type' => 'date']], ['name', ['name' => '']],
            ['options', ['data_type' => 'select']], ['options', ['options' => self::HOUSING['options']]],
            ['options.1.code', ['data_type' => 'select', 'options' => [['code' => 'a', 'label' => 'A'], ['code' => 'a', 'label' => 'B']]]],
            ['weight', ['weight' => 1, 'is_required' => true]], ['weight', [...self::YES_NO, 'weight' => 0]],
            ['is_required', [...self::YES_NO, 'is_required' => false]], ['points_if_no', [...self::YES_NO, 'points_if_no' => null]],
            ['points_if_yes', [...self::YES_NO, 'points_if_yes' => 101]], ['points_if_yes', ['data_type' => 'boolean', 'points_if_yes' => 5, 'points_if_no' => 5]],
            ['options', [...self::HOUSING, 'weight' => null]], ['options', [...self::HOUSING, 'options' => [['code' => 'a', 'label' => 'A', 'points' => 1], ['code' => 'b', 'label' => 'B']]]],
            ['applies_to', ['applies_to' => 'x']],
        ] as [$field, $attributes]) {
            $this->assertInvalid($field, fn () => $this->criterion('new', $attributes));
        }
    }

    public function test_only_a_real_change_adds_a_version(): void
    {
        $criterion = $this->criterion('housing', self::HOUSING);
        $change = fn (array $attributes) => $this->inA(AssessmentCriterionService::class, 'update', $attributes, $criterion)->currentVersion;

        $this->assertSame(1, $change(self::HOUSING)->version);
        $this->assertSame(1, $change(['is_active' => false, 'applies_to' => 'family'])->version);
        $this->assertSame(2, $change(['name' => 'New wording'])->version);
        $this->assertSame(self::HOUSING['options'][1]['label'], $change(['weight' => 5])->options[1]['label']);

        // A new type starts without the old type's settings.
        $changed = $change(['data_type' => 'text']);
        $this->assertSame([4, null, null], [$changed->version, $changed->options, $changed->weight]);
        $this->assertInvalid('code', fn () => $change(['code' => 'other']));
    }

    public function test_answers_are_checked_against_their_type(): void
    {
        $this->criterion('story');
        $this->criterion('rooms', ['data_type' => 'number']);
        $this->criterion('debt', self::YES_NO);
        $this->criterion('housing', self::HOUSING);
        $assessment = $this->startAssessment();

        foreach (['story' => ['a'], 'rooms' => 'many', 'debt' => 'maybe', 'housing' => 'tent', 'unknown' => 'x'] as $code => $wrong) {
            $this->assertInvalid("values.{$code}", fn () => $this->answer($assessment, [$code => $wrong]));
        }

        $this->answer($assessment, ['story' => 'Invented', 'rooms' => 2.5, 'debt' => false, 'housing' => 'rented']);
        $this->answer($assessment, ['story' => null]);
        $this->assertSame(['debt' => false, 'housing' => 'rented', 'rooms' => '2.50', 'story' => null], $this->answers($assessment));
    }

    public function test_the_score_is_a_weighted_average(): void
    {
        $this->criterion('debt', self::YES_NO);
        $this->criterion('housing', self::HOUSING);
        $this->criterion('story');
        $assessment = $this->startAssessment();

        $this->answer($assessment, ['debt' => true]);
        $this->assertInvalid('values.housing', fn () => $this->complete($assessment));

        $this->answer($assessment, ['housing' => 'rented']);
        $done = $this->complete($assessment);

        // (100 × 1 + 50 × 3) / 4
        $this->assertSame('62.50', $done->total_score);
        $this->assertSame($this->admin->id, $done->completed_by_user_id);
    }

    public function test_an_assessment_without_scored_criteria_has_no_score(): void
    {
        $this->criterion('story');

        $this->assertNull($this->complete($this->startAssessment())->total_score);
    }

    public function test_later_changes_to_criteria_do_not_touch_earlier_assessments(): void
    {
        $criterion = $this->criterion('housing', self::HOUSING);
        $done = $this->startAssessment();
        $this->answer($done, ['housing' => 'none']);
        $this->complete($done);
        $open = $this->startAssessment();
        $read = fn () => $this->send($this->admin, 'GET', "/social-assessments/{$done->id}")->assertOk()->json();
        $before = $read();

        $this->inA(AssessmentCriterionService::class, 'update', ['name' => 'Different', 'data_type' => 'boolean', 'is_active' => false], $criterion);
        $added = $this->criterion('added');
        $this->inA(AssessmentCriterionService::class, 'update', ['name' => 'Reworded'], $added);

        $this->assertSame($before, $read());
        $this->assertSame(['Question housing', 'none', '100.00'], [$before['values'][0]['name'], $before['values'][0]['answer'], $before['values'][0]['points']]);

        // A draft keeps the questions it started with; a new one gets the present ones.
        $this->answer($open, ['housing' => 'owned']);
        $this->assertSame('0.00', $this->complete($open)->total_score);
        $new = $this->startAssessment();
        $this->assertSame(['added' => null], $this->answers($new));
        $this->send($this->admin, 'GET', "/social-assessments/{$new->id}")->assertJsonPath('values.0.name', 'Reworded');
    }

    public function test_criteria_apply_to_the_right_subjects(): void
    {
        $this->criterion('both');
        $this->criterion('family', ['applies_to' => 'family']);
        $this->criterion('individual', ['applies_to' => 'individual']);

        $this->assertSame(['both', 'family'], array_keys($this->answers($this->startAssessment())));
        $this->assertSame(['both', 'individual'], array_keys($this->answers($this->startAssessment(['beneficiary_id' => $this->person->id]))));
    }

    public function test_a_family_member_can_be_assessed_individually(): void
    {
        $this->assign($this->family, $this->person);

        $this->assertSame($this->person->id, $this->startAssessment(['beneficiary_id' => $this->person->id])->beneficiary_id);
    }

    public function test_a_closed_assessment_cannot_be_changed(): void
    {
        $done = $this->complete($this->startAssessment());
        $cancelled = $this->startAssessment();
        $this->cancel($cancelled);

        foreach ([$done, $cancelled] as $assessment) {
            $this->assertInvalid('status', fn () => $this->inA(SocialAssessmentService::class, 'update', ['notes' => 'x'], $assessment));
            $this->assertInvalid('status', fn () => $this->complete($assessment));
            $this->assertInvalid('status', fn () => $this->cancel($assessment));
        }
    }

    public function test_a_mistake_is_corrected_by_a_new_assessment(): void
    {
        $draft = $this->startAssessment();
        $this->assertInvalid('corrects_assessment_id', fn () => $this->startAssessment(['corrects_assessment_id' => $draft->id]));

        $wrong = $this->complete($draft);
        $correcting = ['corrects_assessment_id' => $wrong->id];
        $this->assertInvalid('corrects_assessment_id', fn () => $this->startAssessment(['beneficiary_id' => $this->person->id, ...$correcting]));

        $this->cancel($this->startAssessment($correcting));
        $right = $this->startAssessment($correcting);
        $this->assertInvalid('corrects_assessment_id', fn () => $this->startAssessment($correcting));
        $path = "/social-assessments/{$wrong->id}";
        $this->send($this->admin, 'GET', $path)->assertJson(['status' => 'completed', 'corrected_by_assessment_id' => null]);
        $this->complete($right);
        $this->send($this->admin, 'GET', $path)->assertJson(['status' => 'completed', 'corrected_by_assessment_id' => $right->id]);
    }

    public function test_dates_and_researchers_are_checked(): void
    {
        $here = $this->createUser($this->tenantA, 'here@a.test', [], ['A1']);
        $elsewhere = $this->createUser($this->tenantA, 'elsewhere@a.test', [], ['A2']);
        $inactive = $this->createUser($this->tenantA, 'inactive@a.test', [], ['A1'], ['is_active' => false]);
        $foreign = $this->createUser($this->tenantB, 'user@b.test', [], ['B1']);

        $this->assertSame([$this->admin->id, '2026-06-15'], [$this->startAssessment()->researcher_user_id, $this->startAssessment()->assessment_date->toDateString()]);
        $this->assertSame($here->id, $this->startAssessment(['researcher_user_id' => $here->id])->researcher_user_id);

        foreach ([$elsewhere, $inactive, $foreign] as $user) {
            $this->assertInvalid('researcher_user_id', fn () => $this->startAssessment(['researcher_user_id' => $user->id]));
        }

        $this->assertInvalid('assessment_date', fn () => $this->startAssessment(['assessment_date' => '2026-06-16']));
    }

    public function test_archived_subjects_get_no_new_work(): void
    {
        $archived = $this->beneficiary('P9', attributes: ['status' => 'archived']);

        $this->assertInvalid('subject', fn () => $this->startAssessment(['beneficiary_id' => $archived->id]));
    }

    private function cancel(SocialAssessment $assessment): SocialAssessment
    {
        return $this->asTenant($this->tenantA, fn () => $this->app->make(SocialAssessmentService::class)->cancel($this->admin, $assessment));
    }

    /** @return array<string, mixed> Answers by criterion code. */
    private function answers(SocialAssessment $assessment): array
    {
        return $this->asTenant($this->tenantA, fn () => $assessment->values()->with('criterion')->get()
            ->sortBy('criterion.code')->mapWithKeys(fn ($value) => [$value->criterion->code => $value->answer()])->all());
    }
}
