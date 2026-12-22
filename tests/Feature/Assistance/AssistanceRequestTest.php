<?php

namespace Tests\Feature\Assistance;

use App\Domain\Assistance\Services\AssistanceRequestService;
use App\Domain\Beneficiaries\Services\FamilyService;
use App\Domain\SocialAssessment\Services\AssistanceTypeService;
use Illuminate\Support\Facades\DB;

class AssistanceRequestTest extends AssistanceTestCase
{
    public function test_a_draft_can_be_edited_and_is_fixed_by_submission(): void
    {
        $request = $this->draft();
        $this->assertNull($request->request_number);
        $this->update($request, ['priority' => 'urgent', 'notes' => 'Invented note', 'items' => [['kind' => 'money', 'quantity' => '99.95', 'description' => 'Rent']]]);

        $this->submit($request);
        $request = $this->fresh($request);
        $this->assertSame(['in_review', 1, 'urgent'], [$request->status->value, $request->request_number, $request->priority]);
        $this->assertInvalid('status', fn () => $this->update($request, ['reason' => 'Later']));
        $this->assertInvalid('status', fn () => $this->submit($request));

        $this->asTenant($this->tenantA, function () use ($request) {
            $revision = $request->latestRevision();
            $this->assertSame(['Invented reason', 'Invented note'], [$revision->reason, $revision->notes]);
            $this->assertSame([['kind' => 'money', 'quantity' => '99.95', 'unit' => 'EGP']], $revision->items->map->only('kind', 'quantity', 'unit')->all());
            $this->assertNotNull($revision->eligibility_decision_id);
        });
    }

    public function test_items_are_checked(): void
    {
        foreach ([
            'items.0.quantity' => [['kind' => 'money', 'quantity' => 0], ['kind' => 'money', 'quantity' => '1.001'], ['kind' => 'money'], ['kind' => 'money', 'quantity' => '1e3'], ['kind' => 'money', 'quantity' => 1_000_000_000]],
            'items.0.unit' => [['kind' => 'in_kind', 'description' => 'x', 'quantity' => 1], ['kind' => 'money', 'quantity' => 1, 'unit' => 'USD']],
            'items.0.description' => [['kind' => 'in_kind', 'unit' => 'x', 'quantity' => 1]],
            'items.0.estimated_unit_value' => [['kind' => 'money', 'quantity' => 1, 'estimated_unit_value' => 1], ['kind' => 'in_kind', 'description' => 'x', 'unit' => 'x', 'quantity' => 1, 'estimated_unit_value' => -1]],
            'items.0.kind' => [['kind' => 'service', 'quantity' => 1]],
        ] as $field => $items) {
            foreach ($items as $item) {
                $this->assertInvalid($field, fn () => $this->draft(['items' => [$item]]));
            }
        }

        $request = $this->draft(['items' => [], 'reason' => null]);
        $this->assertInvalid('items', fn () => $this->submit($request));
        $this->update($request, ['items' => [['kind' => 'money', 'quantity' => 5]]]);
        $this->assertInvalid('reason', fn () => $this->submit($request));
    }

    public function test_there_is_one_undecided_request_for_each_subject_and_type(): void
    {
        $first = $this->draft();
        $this->assertInvalid('assistance_type_id', fn () => $this->draft());

        // Another type and another subject are free.
        $other = $this->supportType('rent');
        $this->draft(['assistance_type_id' => $other->id]);
        $this->draft(['beneficiary_id' => $this->person->id]);

        $this->submit($first);
        $this->assertInvalid('assistance_type_id', fn () => $this->draft());
        $this->decideStep($this->checker, $first);
        $this->decideStep($this->director, $first);

        // Once approved, a new one can be made; once withdrawn, too.
        $second = $this->draft();
        $this->withdraw($second);
        $this->submit($third = $this->draft());
        $this->assertSame([1, null, 2], [$this->fresh($first)->request_number, $this->fresh($second)->request_number, $this->fresh($third)->request_number]);
    }

    public function test_submission_needs_current_eligibility(): void
    {
        $request = $this->draft(['beneficiary_id' => $this->person->id]);
        $submit = fn () => $this->submit($request);
        $person = ['beneficiary_id' => $this->person->id, 'effective_from' => '2026-01-01'];

        $this->assertInvalid('eligibility', $submit);
        // Expired, for something else, or for someone else: none of it helps.
        $this->decide($this->food, 'eligible', [...$person, 'expires_at' => '2026-06-01']);
        $rent = $this->supportType('rent');
        $this->decide($rent, 'ineligible', $person);
        $this->decide($rent, 'eligible', $person);
        $this->assertInvalid('eligibility', $submit);
        $this->decide($this->food, 'ineligible', ['beneficiary_id' => $this->person->id]);
        $this->assertInvalid('eligibility', $submit);
        $this->decide($this->food, 'eligible', ['beneficiary_id' => $this->person->id]);
        $submit();
        $this->assertSame('in_review', $this->statusOf($request));
    }

    public function test_a_type_can_do_without_eligibility_or_insist_on_an_assessment(): void
    {
        $this->inA(AssistanceTypeService::class, 'update', ['requires_assessment' => true], $this->food);
        $this->assertInvalid('requires_assessment', fn () => $this->inA(AssistanceTypeService::class, 'update', ['requires_eligibility' => false], $this->fresh($this->food)));

        $request = $this->draft();
        $this->assertInvalid('eligibility', fn () => $this->submit($request));
        $assessment = $this->complete($this->startAssessment());
        $this->decide($this->food, 'eligible', ['social_assessment_id' => $assessment->id]);
        $this->submit($request);

        $free = $this->supportType('advice', ['requires_eligibility' => false]);
        $open = $this->submit($this->draft(['assistance_type_id' => $free->id]));
        $this->assertNull($this->asTenant($this->tenantA, fn () => $open->latestRevision()->eligibility_decision_id));
    }

    public function test_the_type_must_be_active_and_meant_for_the_subject(): void
    {
        $families = $this->supportType('families', ['applies_to' => 'family']);
        $this->assertInvalid('assistance_type_id', fn () => $this->draft(['beneficiary_id' => $this->person->id, 'assistance_type_id' => $families->id]));

        $request = $this->draft();
        $this->inA(AssistanceTypeService::class, 'update', ['is_active' => false, 'name' => 'Renamed'], $this->food);
        $this->assertInvalid('assistance_type_id', fn () => $this->submit($request));
        $this->assertInvalid('assistance_type_id', fn () => $this->draft(['beneficiary_id' => $this->person->id]));
        $this->assertSame('Support food', $this->fresh($request)->assistance_type_name);
    }

    public function test_a_type_deactivated_during_review_does_not_stop_the_request(): void
    {
        $request = $this->submit($this->draft());
        $this->inA(AssistanceTypeService::class, 'update', ['is_active' => false], $this->food);
        $this->decideStep($this->checker, $request);
        $this->decideStep($this->director, $request);
        $this->allocate($request, 1);
        $this->assertSame('approved', $this->statusOf($request));
    }

    public function test_an_archived_subject_allows_only_an_end(): void
    {
        $draft = $this->draft();
        $this->submit($review = $this->draft(['assistance_type_id' => $this->supportType('advice', ['requires_eligibility' => false])->id]));
        $this->setFamilyStatus('archived');

        $this->assertInvalid('subject', fn () => $this->submit($draft));
        $this->assertInvalid('subject', fn () => $this->update($draft, ['reason' => 'x']));
        $this->assertInvalid('subject', fn () => $this->decideStep($this->checker, $review));
        $this->withdraw($draft);
        $this->decideStep($this->checker, $review, 'reject');
        $this->assertSame(['withdrawn', 'rejected'], [$this->statusOf($draft), $this->statusOf($review)]);
    }

    public function test_withdrawing_ends_the_round_and_is_final(): void
    {
        $request = $this->submit($this->draft());
        $this->withdraw($request);
        $this->asTenant($this->tenantA, fn () => $this->assertSame('cancelled', $request->approvals()->sole()->status->value));

        foreach ([fn () => $this->submit($request), fn () => $this->withdraw($request), fn () => $this->update($request, []), fn () => $this->decideStep($this->checker, $request)] as $attempt) {
            $this->assertInvalid('status', $attempt);
        }

        $approved = $this->approved();
        $this->assertInvalid('status', fn () => $this->withdraw($approved));
    }

    public function test_access_follows_the_subject_while_submitted_requests_keep_their_branch(): void
    {
        $submitted = $this->submit($this->draft());
        $draft = $this->draft(['assistance_type_id' => $this->supportType('advice', ['requires_eligibility' => false])->id]);
        $this->act(FamilyService::class, 'moveToBranch', $this->admin, $this->family, ['branch_id' => $this->branches['A2']]);

        foreach ([fn () => $this->update($draft, []), fn () => $this->submit($draft), fn () => $this->withdraw($submitted), fn () => $this->decideStep($this->checker, $submitted), fn () => $this->draft()] as $attempt) {
            $this->assertForbidden($attempt);
        }

        $this->submit($draft, $this->admin);
        $this->assertSame([$this->branches['A1'], $this->branches['A2']], [$this->fresh($submitted)->branch_id, $this->fresh($draft)->branch_id]);
    }

    public function test_each_action_needs_its_permission(): void
    {
        $creator = $this->createUser($this->tenantA, 'creator@a.test', ['assistance_requests.create'], ['A1']);
        $submitter = $this->createUser($this->tenantA, 'submitter@a.test', ['assistance_requests.submit'], ['A1']);
        $request = $this->draft(actor: $creator);

        $this->assertForbidden(fn () => $this->submit($request, $creator));
        $this->assertForbidden(fn () => $this->draft(['beneficiary_id' => $this->person->id], $submitter));
        $this->assertForbidden(fn () => $this->update($request, [], $submitter));
        $this->submit($request, $submitter);
        $this->assertForbidden(fn () => $this->act(AssistanceRequestService::class, 'withdraw', $creator, $request));
    }

    private function update($request, array $attributes, $actor = null): void
    {
        $this->act(AssistanceRequestService::class, 'update', $actor ?? $this->officer, $request, $attributes);
    }

    private function withdraw($request): void
    {
        $this->act(AssistanceRequestService::class, 'withdraw', $this->officer, $request);
    }

    private function setFamilyStatus(string $status): void
    {
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('families')->where('id', $this->family->id)->update(['status' => $status]));
    }
}
