<?php

namespace Tests\Feature\Beneficiaries;

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Models\FamilyMember;
use App\Domain\Beneficiaries\Services\BeneficiaryService;
use App\Domain\Beneficiaries\Services\FamilyService;
use App\Domain\Identity\Models\User;
use RuntimeException;

class FamilyMembershipTest extends BeneficiariesTestCase
{
    private Family $first;

    private Family $second;

    private Beneficiary $person;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 12:00:00');
        $this->first = $this->family('F1');
        $this->second = $this->family('F2');
        $this->person = $this->beneficiary('P1');
    }

    public function test_a_family_can_have_several_members_and_a_beneficiary_none(): void
    {
        $this->assertSame([], $this->periods());

        $this->assign($this->first, $this->person, ['is_head' => true]);
        $this->assign($this->first, $this->beneficiary('P2'), ['relationship' => 'spouse']);

        $this->asTenant($this->tenantA, fn () => $this->assertSame(2, $this->first->activeMembers()->count()));
    }

    public function test_an_ordinary_assignment_never_moves_someone(): void
    {
        $this->assign($this->first, $this->person);

        foreach ([$this->first, $this->second] as $family) {
            $this->assertInvalid('beneficiary_id', fn () => $this->assign($family, $this->person));
        }

        $this->assertSame([['F1', '2026-06-15', null]], $this->periods());
    }

    public function test_a_transfer_keeps_the_old_membership(): void
    {
        $this->assign($this->first, $this->person, ['started_at' => '2025-01-01', 'relationship' => 'child', 'notes' => 'Original note']);
        $this->securityLog->clear();

        $this->transfer($this->second, ['transferred_at' => '2026-03-01', 'relationship' => 'spouse']);

        $this->assertSame([['F1', '2025-01-01', '2026-03-01'], ['F2', '2026-03-01', null]], $this->periods());
        $this->asTenant($this->tenantA, function () {
            $old = $this->person->memberships()->whereNotNull('ended_at')->first();
            $this->assertSame(['child', 'Original note'], [$old->relationship->value, $old->notes]);
        });

        $record = $this->securityLog->getRecords()[0];
        $this->assertSame('family_membership.transferred', $record->message);
        $this->assertSame($this->first->id, $record->context['from_family_id']);
        $this->assertSame($this->second->id, $record->context['family_id']);
        $this->assertSame($this->admin->id, $record->context['actor_id']);
    }

    public function test_a_transfer_works_without_a_current_family_but_not_to_the_same_one(): void
    {
        $this->transfer($this->first);
        $this->assertSame([['F1', '2026-06-15', null]], $this->periods());

        $this->assertInvalid('family_id', fn () => $this->transfer($this->first));
    }

    public function test_a_failed_transfer_changes_nothing(): void
    {
        $this->assign($this->first, $this->person);
        $this->securityLog->clear();

        // Fails after the old membership has been ended.
        FamilyMember::creating(fn () => throw new RuntimeException('failure'));

        try {
            $this->transfer($this->second);
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException) {
        } finally {
            FamilyMember::flushEventListeners();
            FamilyMember::clearBootedModels();
        }

        $this->assertSame([['F1', '2026-06-15', null]], $this->periods());
        $this->assertSame([], $this->loggedEvents());
    }

    public function test_a_transfer_with_an_invalid_target_keeps_the_current_membership(): void
    {
        $this->assign($this->first, $this->person);
        $this->assign($this->second, $this->beneficiary('P2'), ['is_head' => true]);

        $this->assertInvalid('is_head', fn () => $this->transfer($this->second, ['is_head' => true]));

        $this->assertSame([['F1', '2026-06-15', null]], $this->periods());
    }

    public function test_ended_memberships_accumulate(): void
    {
        foreach (['2024-01-01' => '2024-02-01', '2024-02-01' => '2024-03-01', '2024-05-01' => '2024-05-01'] as $start => $end) {
            $this->assign($this->first, $this->person, ['started_at' => $start]);
            $this->end(['ended_at' => $end]);
        }

        $this->assertCount(3, $this->periods());
        $this->assertInvalid('beneficiary_id', fn () => $this->end());
        $this->assign($this->second, $this->person);
    }

    public function test_dates_must_be_possible(): void
    {
        $assign = fn (string $date) => fn () => $this->assign($this->first, $this->person, ['started_at' => $date]);

        $this->assertInvalid('started_at', $assign('2026-06-16'));
        $this->assertInvalid('started_at', $assign('2026-02-30'));

        $this->assign($this->first, $this->person, ['started_at' => '2026-02-01']);
        $this->assertInvalid('ended_at', fn () => $this->end(['ended_at' => '2026-01-31']));
        $this->assertInvalid('ended_at', fn () => $this->end(['ended_at' => '2026-06-16']));
        $this->assertInvalid('transferred_at', fn () => $this->transfer($this->second, ['transferred_at' => '2026-01-31']));

        // A later membership must not reach back into an earlier one.
        $this->end(['ended_at' => '2026-03-01']);
        $this->assertInvalid('started_at', $assign('2026-02-28'));
        $this->assign($this->second, $this->person, ['started_at' => '2026-03-01']);
    }

    public function test_today_is_the_charitys_own_date(): void
    {
        // Already 1 July in Cairo.
        $this->travelTo('2026-06-30 22:30:00');

        $this->assign($this->first, $this->person);

        $this->assertSame([['F1', '2026-07-01', null]], $this->periods());
    }

    public function test_members_and_family_share_a_branch(): void
    {
        $elsewhere = $this->family('F3', 'A2');
        $this->assertInvalid('family_id', fn () => $this->assign($elsewhere, $this->person));

        $this->assign($this->first, $this->person);
        $this->assertInvalid('family_id', fn () => $this->transfer($elsewhere));

        $move = ['branch_id' => $this->branches['A2']];
        $this->asTenant($this->tenantA, function () use ($move) {
            $this->assertInvalid('branch_id', fn () => $this->app->make(BeneficiaryService::class)->update($this->admin, $this->person, $move));
            $this->assertInvalid('branch_id', fn () => $this->app->make(FamilyService::class)->update($this->admin, $this->first, $move));
        });

        // The explicit way: end, move, join.
        $this->end();
        $this->asTenant($this->tenantA, fn () => $this->app->make(BeneficiaryService::class)->update($this->admin, $this->person, $move));
        $this->assign($elsewhere, $this->person);
        $this->assertCount(2, $this->periods());
    }

    public function test_a_family_moves_with_its_active_members_only(): void
    {
        $former = $this->beneficiary('P2');
        $this->assign($this->first, $this->person, ['is_head' => true]);
        $this->assign($this->first, $former);
        $this->asTenant($this->tenantA, fn () => $this->memberships()->end($this->admin, $former));
        $this->securityLog->clear();

        $this->move();

        [$here, $there] = [$this->branches['A1'], $this->branches['A2']];
        $this->asTenant($this->tenantA, function () use ($former, $here, $there) {
            $this->assertSame([$there, $there, $here], [$this->first->fresh()->branch_id, $this->person->fresh()->branch_id, $former->fresh()->branch_id]);
            $this->assertSame([$there], $this->person->memberships()->pluck('branch_id')->all());
            $this->assertSame([$here], $former->memberships()->pluck('branch_id')->all());
        });

        $record = $this->securityLog->getRecords()[0];
        $this->assertSame('family.moved', $record->message);
        $this->assertSame([['branch_id' => $here], ['branch_id' => $there], [$this->person->id]],
            [$record->context['before'], $record->context['after'], $record->context['beneficiary_ids']]);
    }

    public function test_a_failed_move_changes_nothing(): void
    {
        $this->assign($this->first, $this->person);
        $this->securityLog->clear();

        // Fails after the members have been moved.
        Family::updating(fn () => throw new RuntimeException('failure'));

        try {
            $this->move();
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException) {
        } finally {
            Family::flushEventListeners();
            Family::clearBootedModels();
        }

        $this->asTenant($this->tenantA, fn () => $this->assertSame(
            array_fill(0, 3, $this->branches['A1']),
            [$this->first->fresh()->branch_id, $this->person->fresh()->branch_id, $this->person->activeMembership->branch_id],
        ));
        $this->assertSame([], $this->loggedEvents());
    }

    public function test_moving_a_family_needs_permission_for_it_and_its_members_in_both_branches(): void
    {
        $this->assign($this->first, $this->person);
        $both = ['families.update', 'beneficiaries.update'];
        $refused = [
            $this->createUser($this->tenantA, 'source@a.test', $both, ['A1']),
            $this->createUser($this->tenantA, 'target@a.test', $both, ['A2']),
            $this->createUser($this->tenantA, 'families@a.test', ['families.update'], ['A1', 'A2']),
            $this->createUser($this->tenantA, 'people@a.test', ['beneficiaries.update'], ['A1', 'A2']),
        ];

        foreach ($refused as $actor) {
            $this->assertForbidden(fn () => $this->move($actor));
        }

        $this->assertForbidden(fn () => $this->move(branch: 'B1'));
        $this->move($this->createUser($this->tenantA, 'mover@a.test', $both, ['A1', 'A2']));
    }

    public function test_an_archived_family_cannot_move(): void
    {
        $this->first = $this->family('F3', attributes: ['status' => 'archived']);

        $this->assertInvalid('status', fn () => $this->move());
    }

    public function test_archived_records_cannot_join_and_active_members_cannot_be_archived(): void
    {
        $this->assertInvalid('beneficiary_id', fn () => $this->assign($this->first, $this->beneficiary('P2', attributes: ['status' => 'archived'])));
        $this->assertInvalid('family_id', fn () => $this->assign($this->family('F3', attributes: ['status' => 'archived']), $this->person));

        $this->assign($this->first, $this->person);
        $this->asTenant($this->tenantA, function () {
            $this->assertInvalid('status', fn () => $this->app->make(BeneficiaryService::class)->archive($this->admin, $this->person));
            $this->assertInvalid('status', fn () => $this->app->make(FamilyService::class)->archive($this->admin, $this->first));
        });
    }

    public function test_the_head_can_be_replaced_and_removed(): void
    {
        $spouse = $this->beneficiary('P2');
        $this->assign($this->first, $this->person, ['is_head' => true]);
        $this->assertInvalid('is_head', fn () => $this->assign($this->first, $spouse, ['is_head' => true]));
        $this->assign($this->first, $spouse, ['relationship' => 'spouse']);
        $this->securityLog->clear();

        $this->changeHead($spouse, ['former_head_relationship' => 'spouse']);
        $this->assertSame(['P1' => [false, 'spouse', null], 'P2' => [true, null, null]], $this->heads());
        $this->assertSame(['family.head_changed'], $this->loggedEvents());

        $this->changeHead(null);
        $this->assertSame(['P1' => [false, 'spouse', null], 'P2' => [false, null, null]], $this->heads());

        $this->assertInvalid('beneficiary_id', fn () => $this->changeHead($this->beneficiary('P3')));
    }

    public function test_ending_the_heads_membership_leaves_a_family_without_a_head(): void
    {
        $this->assign($this->first, $this->person, ['is_head' => true]);
        $this->end();

        $this->assertSame(['P1' => [true, null, '2026-06-15']], $this->heads());
        $this->asTenant($this->tenantA, fn () => $this->assertNotNull($this->person->fresh()));
        $this->assign($this->first, $this->beneficiary('P2'), ['is_head' => true]);
    }

    public function test_active_memberships_can_be_corrected_but_ended_ones_cannot(): void
    {
        $member = $this->assign($this->first, $this->person, ['relationship' => 'child']);
        $update = fn (array $changes) => $this->asTenant($this->tenantA, fn () => $this->memberships()->update($this->admin, $member, $changes));

        $this->assertSame('grandchild', $update(['relationship' => 'grandchild'])->relationship->value);
        $this->assertInvalid('relationship', fn () => $update(['relationship' => 'neighbour']));

        $this->end();
        $this->assertInvalid('membership', fn () => $update(['relationship' => 'child']));
    }

    public function test_membership_changes_need_permission_and_branch(): void
    {
        $everythingElse = ['families.view', 'families.create', 'families.update', 'families.archive', 'beneficiaries.view'];
        $viewer = $this->createUser($this->tenantA, 'viewer@a.test', $everythingElse, ['A1']);
        $elsewhere = $this->createUser($this->tenantA, 'elsewhere@a.test', ['families.manage_members', 'beneficiaries.view'], ['A2']);
        $manager = $this->createUser($this->tenantA, 'manager@a.test', ['families.manage_members', 'beneficiaries.view'], ['A1']);
        $free = $this->beneficiary('P2');
        $member = $this->assign($this->first, $this->person);

        foreach ([$viewer, $elsewhere] as $actor) {
            $this->asTenant($this->tenantA, function () use ($actor, $free, $member) {
                $this->assertForbidden(fn () => $this->memberships()->assign($actor, $this->first, $free));
                $this->assertForbidden(fn () => $this->memberships()->end($actor, $this->person));
                $this->assertForbidden(fn () => $this->memberships()->transfer($actor, $this->person, $this->second));
                $this->assertForbidden(fn () => $this->memberships()->changeHead($actor, $this->first, $this->person));
                $this->assertForbidden(fn () => $this->memberships()->update($actor, $member, ['notes' => 'x']));
            });
        }

        // Permission is checked even when there is no membership to change.
        $this->asTenant($this->tenantA, fn () => $this->assertForbidden(fn () => $this->memberships()->end($viewer, $free)));

        // Refused for the person's branch, before saying anything about them.
        $unreachable = $this->beneficiary('P3', 'A2');
        $this->asTenant($this->tenantA, function () use ($manager, $unreachable) {
            $this->assertForbidden(fn () => $this->memberships()->assign($manager, $this->first, $unreachable));
            $this->assertForbidden(fn () => $this->memberships()->end($manager, $unreachable));
        });

        $this->asTenant($this->tenantA, fn () => $this->memberships()->transfer($manager, $this->person, $this->second));
        $this->assertSame('F2', $this->periods()[1][0]);
    }

    private function transfer(Family $family, array $attributes = []): FamilyMember
    {
        return $this->asTenant($this->tenantA, fn () => $this->memberships()->transfer($this->admin, $this->person, $family, $attributes));
    }

    private function move(?User $actor = null, string $branch = 'A2'): Family
    {
        return $this->asTenant($this->tenantA, fn () => $this->app->make(FamilyService::class)
            ->moveToBranch($actor ?? $this->admin, $this->first, ['branch_id' => $this->branches[$branch]]));
    }

    private function end(array $attributes = []): FamilyMember
    {
        return $this->asTenant($this->tenantA, fn () => $this->memberships()->end($this->admin, $this->person, $attributes));
    }

    private function changeHead(?Beneficiary $head, array $attributes = []): void
    {
        $this->asTenant($this->tenantA, fn () => $this->memberships()->changeHead($this->admin, $this->first, $head, $attributes));
    }

    /** @return list<array{string, string, ?string}> Family, start and end of each membership, oldest first. */
    private function periods(): array
    {
        return $this->asTenant($this->tenantA, fn () => $this->person->memberships()->with('family')->orderBy('started_at')->orderByRaw('ended_at nulls last')->get()
            ->map(fn (FamilyMember $m) => [$m->family->family_code, $m->started_at->toDateString(), $m->ended_at?->toDateString()])->all());
    }

    private function heads(): array
    {
        return $this->asTenant($this->tenantA, fn () => $this->first->memberships()->with('beneficiary')->get()->sortBy('beneficiary.beneficiary_code')
            ->mapWithKeys(fn (FamilyMember $m) => [$m->beneficiary->beneficiary_code => [$m->is_head, $m->relationship?->value, $m->ended_at?->toDateString()]])->all());
    }
}
