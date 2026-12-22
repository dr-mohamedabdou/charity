<?php

namespace Tests\Feature\Assistance;

use App\Domain\Assistance\Services\AllocationService;
use App\Domain\Assistance\Services\DistributionService;
use App\Domain\SocialAssessment\Services\AssistanceTypeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DistributionTest extends AssistanceTestCase
{
    public function test_a_request_is_complete_when_everything_is_delivered(): void
    {
        $request = $this->approved();
        [$cash, $more, $boxes] = [$this->allocate($request, 600), $this->allocate($request, '400.00'), $this->allocate($request, 10, 1)];

        $first = $this->deliver($request, [$cash->id => 600]);
        $this->deliver($request, [$boxes->id => '2.5']);
        $this->assertSame('2026-06-15', $first->distributed_on->toDateString());
        $this->assertSame('approved', $this->statusOf($request));
        $this->deliver($request, [$boxes->id => '7.5']);
        $this->assertSame('10.00', $this->fresh($boxes)->delivered_quantity);
        $this->assertSame('approved', $this->statusOf($request));

        $this->deliver($request, [$more->id => 400]);
        $this->assertSame('completed', $this->statusOf($request));
        $this->assertInvalid('status', fn () => $this->deliver($request, [$more->id => 1]));
        $this->assertInvalid('status', fn () => $this->allocate($request, 1));
    }

    public function test_no_more_is_allocated_than_approved_or_delivered_than_allocated(): void
    {
        $request = $this->approved();
        $this->assertInvalid('quantity', fn () => $this->allocate($request, '1000.01'));
        $allocation = $this->allocate($request, 999);
        $this->assertInvalid('quantity', fn () => $this->allocate($request, '1.01'));
        $this->allocate($request, 1);
        $this->assertInvalid('quantity', fn () => $this->allocate($request, '0.01'));

        $this->assertInvalid('items.0.quantity', fn () => $this->deliver($request, [$allocation->id => '999.01']));
        $this->deliver($request, [$allocation->id => 500]);
        $this->assertInvalid('items.0.quantity', fn () => $this->deliver($request, [$allocation->id => '499.01']));
        $this->assertInvalid('items.0.quantity', fn () => $this->deliver($request, [$allocation->id => 0]));
        $this->assertInvalid('items.1.allocation_id', fn () => $this->deliver($request, [], ['items' => array_fill(0, 2, ['allocation_id' => $allocation->id, 'quantity' => 1])]));

        // Nothing that belongs to another request.
        $other = $this->approved();
        $this->assertInvalid('approved_item_id', fn () => $this->allocate($other, 1, attributes: ['approved_item_id' => $this->approvedItems($request)[0]]));
        $this->assertInvalid('items.0.allocation_id', fn () => $this->deliver($other, [$allocation->id => 1]));
    }

    public function test_nothing_is_allocated_or_delivered_before_approval(): void
    {
        $approved = $this->approved();
        $allocation = $this->allocate($approved, 1);
        $request = $this->submit($this->draft());

        $item = ['approved_item_id' => $this->approvedItems($approved)[0]];
        $this->assertInvalid('status', fn () => $this->act(AllocationService::class, 'allocate', $this->admin, $request, [...$item, 'quantity' => 1, 'client_reference' => (string) Str::uuid()]));
        $this->assertInvalid('status', fn () => $this->deliver($request, [$allocation->id => 1]));
    }

    public function test_what_is_released_can_be_allocated_again(): void
    {
        $request = $this->approved();
        $allocation = $this->allocate($request, 1000);
        $this->deliver($request, [$allocation->id => 300]);
        $this->assertInvalid('reason', fn () => $this->release($allocation, ''));
        $released = $this->release($allocation);
        $this->assertSame(['300.00', '700.00'], [$released->delivered_quantity, $released->released_quantity]);

        $this->assertInvalid('quantity', fn () => $this->release($allocation));
        $this->assertInvalid('items.0.quantity', fn () => $this->deliver($request, [$allocation->id => 1]));
        $this->assertInvalid('quantity', fn () => $this->allocate($request, '700.01'));
        $this->allocate($request, 700);
    }

    public function test_a_wrong_delivery_is_reversed_once_and_stays_visible(): void
    {
        $request = $this->approved(['items' => [['kind' => 'money', 'quantity' => 100]]]);
        $allocation = $this->allocate($request, 100);
        $delivery = $this->deliver($request, [$allocation->id => 100]);
        $this->assertSame('completed', $this->statusOf($request));

        $this->assertInvalid('reason', fn () => $this->reverse($delivery, ''));
        $reversed = $this->reverse($delivery);
        $this->assertSame(['Invented mistake', $this->admin->id, '100.00'], [$reversed->reversal_reason, $reversed->reversed_by_user_id, $reversed->items[0]->quantity]);
        $this->assertSame(['approved', '0.00'], [$this->statusOf($request), $this->fresh($allocation)->delivered_quantity]);
        $this->assertInvalid('reversed_at', fn () => $this->reverse($delivery));

        $this->deliver($request, [$allocation->id => 100]);
        $this->assertSame('completed', $this->statusOf($request));
    }

    public function test_closing_cancels_the_rest(): void
    {
        $request = $this->approved();
        [$cash, $boxes] = [$this->allocate($request, 1000), $this->allocate($request, 4, 1)];
        $delivery = $this->deliver($request, [$cash->id => 250]);
        $this->assertInvalid('reason', fn () => $this->close($request, ''));
        $this->close($request);

        $this->assertSame(['closed', '750.00', '4.00'], [$this->statusOf($request), $this->fresh($cash)->released_quantity, $this->fresh($boxes)->released_quantity]);
        $this->assertInvalid('status', fn () => $this->deliver($request, [$cash->id => 1]));
        $this->assertInvalid('status', fn () => $this->close($request));

        // A mistake found later opens it again, to be put right; it can then be closed again.
        $this->reverse($delivery);
        $this->assertSame('approved', $this->statusOf($request));
        $this->close($request, 'Second reason');
        // Neither the first reason nor the first release is replaced.
        $this->asTenant($this->tenantA, fn () => $this->assertSame([['Invented reason', 'Second reason'], [['750.00', 'Invented reason'], ['250.00', 'Second reason']]], [
            $request->closures()->pluck('reason')->all(), $cash->releases()->get()->map(fn ($r) => [$r->quantity, $r->reason])->all(),
        ]));
        $this->assertSame('1000.00', $this->fresh($cash)->released_quantity);
        $this->assertSame('closed', $this->statusOf($request));
    }

    public function test_a_decision_against_the_subject_stops_delivery_but_expiry_does_not(): void
    {
        $request = $this->approved();
        $allocation = $this->allocate($request, 10);
        $this->decide($this->food, 'eligible', ['expires_at' => '2026-06-20']);
        $this->travelTo('2026-07-15 12:00:00');
        $this->deliver($request, [$allocation->id => 1]);
        $this->allocate($request, 1);

        $this->decide($this->food, 'eligible');
        foreach (['suspended', 'ineligible'] as $status) {
            $this->decide($this->food, $status);
            $this->assertInvalid('eligibility', fn () => $this->deliver($request, [$allocation->id => 1]));
            $this->assertInvalid('eligibility', fn () => $this->allocate($request, 1));
        }

        $this->release($allocation);
        $this->close($request);
    }

    public function test_a_rule_added_after_approval_does_not_stop_delivery(): void
    {
        $free = $this->supportType('advice', ['requires_eligibility' => false]);
        $request = $this->approved(['assistance_type_id' => $free->id]);
        $this->inA(AssistanceTypeService::class, 'update', ['requires_eligibility' => true], $free);
        $this->deliver($request, [$this->allocate($request, 1)->id => 1]);
    }

    public function test_dates_and_recipients_are_checked(): void
    {
        $request = $this->approved();
        $allocation = $this->allocate($request, 100);
        $this->assertInvalid('planned_on', fn () => $this->allocate($request, 1, attributes: ['planned_on' => '2026-06-14']));
        $this->travelTo('2026-06-20 12:00:00');
        $deliver = fn (array $attributes) => $this->deliver($request, [$allocation->id => 1], $attributes);

        $this->assertInvalid('distributed_on', fn () => $deliver(['distributed_on' => '2026-06-21']));
        $this->assertInvalid('distributed_on', fn () => $deliver(['distributed_on' => '2026-06-14']));
        $deliver(['distributed_on' => '2026-06-15']);

        $this->assertInvalid('recipient_beneficiary_id', fn () => $deliver(['recipient_beneficiary_id' => $this->person->id]));
        $this->assertInvalid('recipient_beneficiary_id', fn () => $deliver(['recipient_name' => null, 'recipient_relationship' => null]));
        $this->assertInvalid('recipient_relationship', fn () => $deliver(['recipient_relationship' => null]));
        $this->assertInvalid('recipient_beneficiary_id', fn () => $deliver(['recipient_beneficiary_id' => $this->person->id, 'recipient_name' => 'x', 'recipient_relationship' => 'x']));
        $member = $this->assign($this->family, $this->person);
        $this->assertSame($this->person->id, $deliver(['recipient_beneficiary_id' => $this->person->id])->recipient_beneficiary_id);

        // For one person: that person or someone from the same family.
        $this->decide($this->food, 'eligible', ['beneficiary_id' => $this->person->id]);
        $own = $this->approved(['beneficiary_id' => $this->person->id]);
        $share = $this->allocate($own, 10);
        $this->assign($this->family, $relative = $this->beneficiary('P2'));
        foreach ([$this->person, $relative] as $recipient) {
            $this->deliver($own, [$share->id => 1], ['recipient_beneficiary_id' => $recipient->id]);
        }
        $this->assertInvalid('recipient_beneficiary_id', fn () => $this->deliver($own, [$share->id => 1], ['recipient_beneficiary_id' => $this->beneficiary('P3')->id]));

        // Former members no longer count.
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('family_members')->where('id', $member->id)->update(['ended_at' => now()]));
        $this->assertInvalid('recipient_beneficiary_id', fn () => $deliver(['recipient_beneficiary_id' => $this->person->id]));
    }

    public function test_money_and_goods_are_delivered_separately_by_suitable_methods(): void
    {
        $request = $this->approved();
        [$cash, $boxes] = [$this->allocate($request, 10), $this->allocate($request, 5, 1)];
        $this->assertInvalid('items', fn () => $this->deliver($request, [$cash->id => 1, $boxes->id => 1]));
        $this->assertInvalid('delivery_method', fn () => $this->deliver($request, [$boxes->id => 1], ['delivery_method' => 'cash']));
        $this->assertInvalid('delivery_method', fn () => $this->deliver($request, [$cash->id => 1], ['delivery_method' => 'home_delivery']));

        $this->assertSame(['money', 'in_kind'], [
            $this->deliver($request, [$cash->id => 1], ['delivery_method' => 'cash'])->kind,
            $this->deliver($request, [$boxes->id => 1], ['delivery_method' => 'home_delivery'])->kind,
        ]);
    }

    public function test_a_delivery_is_not_dated_before_its_allocation(): void
    {
        $request = $this->approved();
        $this->travelTo('2026-06-20 12:00:00');
        $allocation = $this->allocate($request, 10);
        $this->travelTo('2026-06-25 12:00:00');

        $this->assertInvalid('distributed_on', fn () => $this->deliver($request, [$allocation->id => 1], ['distributed_on' => '2026-06-19']));
        $this->deliver($request, [$allocation->id => 1], ['distributed_on' => '2026-06-20']);
    }

    public function test_the_final_approver_does_not_record_the_delivery(): void
    {
        $permissions = ['assistance_allocations.manage', 'assistance_distributions.record'];
        $role = $this->asTenant($this->tenantA, fn () => $this->createRole('delivers', $permissions));
        $this->asTenant($this->tenantA, fn () => $this->attachRole($this->director, $role));
        $this->asTenant($this->tenantA, fn () => $this->attachRole($this->checker, $role));
        $request = $this->approved();
        $allocation = $this->allocate($request, 10);
        $deliver = fn ($actor) => $this->act(DistributionService::class, 'deliver', $actor, $request, $this->delivery([$allocation->id => 1]));

        $this->assertForbidden(fn () => $deliver($this->director));
        // Someone who approved an earlier step may.
        $deliver($this->checker);
    }

    public function test_the_same_submission_is_saved_once(): void
    {
        $request = $this->approved();
        $reference = ['client_reference' => (string) Str::uuid()];
        $allocation = $this->allocate($request, 10, attributes: $reference);
        $this->assertInvalid('client_reference', fn () => $this->allocate($request, 10, attributes: $reference));
        $this->deliver($request, [$allocation->id => 1], $reference);
        $this->assertInvalid('client_reference', fn () => $this->deliver($request, [$allocation->id => 1], $reference));
        $this->assertSame('1.00', $this->fresh($allocation)->delivered_quantity);
    }

    public function test_an_archived_subject_receives_nothing_more(): void
    {
        $request = $this->approved();
        $allocation = $this->allocate($request, 10);
        $delivery = $this->deliver($request, [$allocation->id => 1]);
        $this->withDatabaseTenant($this->tenantA, fn () => DB::table('families')->where('id', $this->family->id)->update(['status' => 'archived']));

        $this->assertInvalid('subject', fn () => $this->allocate($request, 1));
        $this->assertInvalid('subject', fn () => $this->deliver($request, [$allocation->id => 1]));
        $this->reverse($delivery);
        $this->release($allocation);
        $this->close($request);
    }

    private function release($allocation, string $reason = 'Invented reason')
    {
        return $this->act(AllocationService::class, 'release', $this->admin, $allocation, ['reason' => $reason]);
    }

    private function close($request, string $reason = 'Invented reason')
    {
        return $this->act(AllocationService::class, 'close', $this->admin, $request, ['reason' => $reason]);
    }

    private function reverse($delivery, string $reason = 'Invented mistake')
    {
        return $this->act(DistributionService::class, 'reverse', $this->admin, $delivery, ['reason' => $reason]);
    }
}
