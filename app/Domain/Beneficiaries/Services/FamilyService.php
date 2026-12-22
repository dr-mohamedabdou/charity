<?php

namespace App\Domain\Beneficiaries\Services;

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Models\ManagedRecord;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** @extends ManagedRecordService<Family> */
class FamilyService extends ManagedRecordService
{
    protected function model(): string
    {
        return Family::class;
    }

    protected function module(): string
    {
        return 'families';
    }

    protected function entity(): string
    {
        return 'family';
    }

    protected function branchChangeRefusal(): string
    {
        return 'This family has active members. Move the family to take them with it.';
    }

    /**
     * Moves a family and all its active members to another branch, or changes nothing.
     * Ended memberships keep the branch they had.
     */
    public function moveToBranch(User $actor, Family $family, array $attributes): Family
    {
        return $this->transaction(function () use ($actor, $family, $attributes) {
            Gate::forUser($actor)->authorize('families.update', $family);
            $target = $this->branch(Validator::make($attributes, ['branch_id' => ['required', 'uuid']])->validate()['branch_id']);

            // Beneficiaries are locked before the family, as in FamilyMembershipService.
            $memberIds = $this->activeMemberIds($family);
            Beneficiary::whereKey($memberIds)->orderBy('id')->lockForUpdate()->get(['id']);
            $family = $this->lock($family);

            // Members share the family's branch, so one check covers all of them.
            foreach (['families.update', ...($memberIds === [] ? [] : ['beneficiaries.update'])] as $permission) {
                Gate::forUser($actor)->authorize($permission, $family);
                Gate::forUser($actor)->authorize($permission, $target);
            }

            $this->ensure(! $family->isArchived(), 'status', 'An archived record cannot be changed.');
            $this->ensure($this->activeMemberIds($family) === $memberIds, 'family',
                'The members were changed by someone else. Reload and try again.');

            $from = $family->branch_id;

            if ($from === $target->id) {
                return $family;
            }

            $constraints = 'family_members_active_family_branch_foreign, family_members_active_beneficiary_branch_foreign';
            DB::statement("SET CONSTRAINTS {$constraints} DEFERRED");
            Beneficiary::whereKey($memberIds)->update(['branch_id' => $target->id]);
            $family->activeMembers()->update(['branch_id' => $target->id]);
            $family->forceFill(['branch_id' => $target->id])->save();
            // Checks everything now rather than at the end of the request.
            DB::statement("SET CONSTRAINTS {$constraints} IMMEDIATE");

            $this->record('moved', $actor, $family, [
                'before' => ['branch_id' => $from], 'after' => ['branch_id' => $target->id], 'beneficiary_ids' => $memberIds,
            ]);

            return $family;
        });
    }

    /** @return list<string> */
    private function activeMemberIds(Family $family): array
    {
        return $family->activeMembers()->orderBy('beneficiary_id')->pluck('beneficiary_id')->all();
    }

    protected function requiredFields(): array
    {
        return ['family_code', 'name'];
    }

    protected function rules(?ManagedRecord $record): array
    {
        return [
            'family_code' => ['string', 'max:50', Rule::unique('families')->ignore($record?->id)],
            'name' => ['string', 'max:255'],
            'address' => ['string', 'max:1000'],
            'city' => ['string', 'max:100'],
            'district' => ['string', 'max:100'],
            'notes' => ['string', 'max:5000'],
        ];
    }
}
