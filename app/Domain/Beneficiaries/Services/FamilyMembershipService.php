<?php

namespace App\Domain\Beneficiaries\Services;

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Models\FamilyMember;
use App\Domain\Beneficiaries\Relationship;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Starts, ends and transfers family memberships on behalf of an actor.
 *
 * PostgreSQL guarantees one active membership per beneficiary. The checks here add clear
 * messages, and the row locks make simultaneous requests wait for each other. Locks are
 * always taken in this order: beneficiary, family, membership.
 */
class FamilyMembershipService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly SecurityLog $log,
    ) {}

    /** Adds a beneficiary who has no active family. It never moves someone: see transfer(). */
    public function assign(User $actor, Family $family, Beneficiary $beneficiary, array $attributes = []): FamilyMember
    {
        return $this->transaction(function () use ($actor, $family, $beneficiary, $attributes) {
            [$beneficiary, $family] = $this->lockBoth($actor, $beneficiary, $family);

            $this->ensure($beneficiary->activeMembership === null, 'beneficiary_id',
                'This beneficiary already belongs to a family. End that membership or use a transfer.');

            $data = $this->validate($attributes, 'started_at');
            $member = $this->start($family, $beneficiary, $data);
            $this->record('family_membership.started', $actor, $member);

            return $member;
        });
    }

    public function end(User $actor, Beneficiary $beneficiary, array $attributes = []): FamilyMember
    {
        return $this->transaction(function () use ($actor, $beneficiary, $attributes) {
            $beneficiary = $this->lockBeneficiary($actor, $beneficiary);
            $member = $this->activeMembership($actor, $beneficiary);
            $this->ensure($member !== null, 'beneficiary_id', 'This beneficiary has no active family membership.');

            $data = Validator::make($attributes, ['ended_at' => $this->dateRules()])->validate();
            $this->finish($member, $data['ended_at'] ?? $this->today(), 'ended_at');
            $this->record('family_membership.ended', $actor, $member);

            return $member;
        });
    }

    /**
     * Ends the active membership, if there is one, and starts one in the new family on the
     * same date. Either both happen or neither does.
     */
    public function transfer(User $actor, Beneficiary $beneficiary, Family $newFamily, array $attributes = []): FamilyMember
    {
        return $this->transaction(function () use ($actor, $beneficiary, $newFamily, $attributes) {
            [$beneficiary, $newFamily] = $this->lockBoth($actor, $beneficiary, $newFamily);
            $current = $this->activeMembership($actor, $beneficiary);
            $this->ensure($current?->family_id !== $newFamily->id, 'family_id', 'The beneficiary already belongs to this family.');

            $data = $this->validate($attributes, 'transferred_at');
            $data['transferred_at'] ??= $this->today();

            if ($current !== null) {
                $this->finish($current, $data['transferred_at'], 'transferred_at');
            }

            $member = $this->start($newFamily, $beneficiary, $data);
            $this->record('family_membership.transferred', $actor, $member, [
                'from_family_id' => $current?->family_id, 'ended_membership_id' => $current?->id,
            ]);

            return $member;
        });
    }

    /** Corrects the relationship or notes of an active membership. */
    public function update(User $actor, FamilyMember $member, array $attributes): FamilyMember
    {
        return $this->transaction(function () use ($actor, $member, $attributes) {
            $this->lockFamily($actor, $member->family);
            $member = FamilyMember::whereKey($member->id)->lockForUpdate()->first();
            // PostgreSQL does not offer ended memberships for locking.
            $this->ensure($member !== null, 'membership', 'An ended membership cannot be changed.');

            $data = Validator::make($attributes, [
                'relationship' => ['sometimes', 'nullable', Rule::enum(Relationship::class)],
                'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            ])->validate();
            $this->ensure(! $member->is_head || ($data['relationship'] ?? null) === null, 'relationship',
                'The head of the family has no relationship to themselves.');

            $member->forceFill($data)->save();

            if ($member->wasChanged()) {
                $this->record('family_membership.updated', $actor, $member, [
                    'fields' => array_values(array_intersect(array_keys($data), array_keys($member->getChanges()))),
                ]);
            }

            return $member;
        });
    }

    /**
     * Makes an active member the head, or leaves the family without one. The former head stays
     * a member. Other members' relationships are not guessed and may need correcting.
     */
    public function changeHead(User $actor, Family $family, ?Beneficiary $newHead, array $attributes = []): void
    {
        $this->transaction(function () use ($actor, $family, $newHead, $attributes) {
            $family = $this->lockFamily($actor, $family);
            $data = Validator::make($attributes, [
                'former_head_relationship' => ['nullable', Rule::enum(Relationship::class)],
            ])->validate();

            // Locked, because a membership can end without a lock on the family.
            $former = $family->activeMembers()->where('is_head', true)->lockForUpdate()->first();
            $new = null;

            if ($newHead !== null) {
                $new = $family->activeMembers()->where('beneficiary_id', $newHead->id)->lockForUpdate()->first();
                $this->ensure($new !== null, 'beneficiary_id', 'The head must be an active member of the family.');
            }

            if ($former?->id === $new?->id) {
                return;
            }

            // The former head steps down first, so that there are never two.
            $former?->forceFill(['is_head' => false, 'relationship' => $data['former_head_relationship'] ?? null])->save();
            $new?->forceFill(['is_head' => true, 'relationship' => null])->save();

            $this->log->changed('family.head_changed', [
                'actor_id' => $actor->id, 'entity_type' => 'family', 'entity_id' => $family->id,
                'before' => ['beneficiary_id' => $former?->beneficiary_id],
                'after' => ['beneficiary_id' => $new?->beneficiary_id],
            ]);
        });
    }

    private function start(Family $family, Beneficiary $beneficiary, array $data): FamilyMember
    {
        $startedAt = $data['started_at'] ?? $data['transferred_at'] ?? $this->today();
        $field = isset($data['transferred_at']) ? 'transferred_at' : 'started_at';
        $isHead = (bool) ($data['is_head'] ?? false);
        $relationship = $data['relationship'] ?? null;

        // Periods may touch on one day, but not overlap.
        $lastEnded = $beneficiary->memberships()->max('ended_at');
        $this->ensure($lastEnded === null || $startedAt >= substr($lastEnded, 0, 10), $field,
            'The date must not be before the end of the previous membership.');
        $this->ensure(! $isHead || $relationship === null, 'relationship', 'The head of the family has no relationship to themselves.');
        $this->ensure(! $isHead || $family->activeMembers()->where('is_head', true)->doesntExist(), 'is_head',
            'This family already has a head. Change the head instead.');

        $member = new FamilyMember;
        $member->forceFill([
            'family_id' => $family->id,
            'beneficiary_id' => $beneficiary->id,
            'branch_id' => $family->branch_id,
            'relationship' => $relationship,
            'is_head' => $isHead,
            'started_at' => $startedAt,
            'notes' => $data['notes'] ?? null,
        ])->save();

        return $member;
    }

    private function finish(FamilyMember $member, string $date, string $field): void
    {
        $this->ensure($date >= $member->started_at->toDateString(), $field,
            'The date must not be before the start of the current membership.');

        $member->forceFill(['ended_at' => $date])->save();
    }

    private function validate(array $attributes, string $dateField): array
    {
        return Validator::make($attributes, [
            'relationship' => ['nullable', Rule::enum(Relationship::class)],
            'is_head' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
            $dateField => $this->dateRules(),
        ])->validate();
    }

    /** "Active" means no end date, so a future end date would free the beneficiary too early. */
    private function dateRules(): array
    {
        return ['nullable', 'date_format:Y-m-d', 'after:1900-01-01', "before_or_equal:{$this->today()}"];
    }

    /** Today where the charity is, not in UTC. */
    private function today(): string
    {
        return now($this->context->current()->timezone)->toDateString();
    }

    /** @return array{Beneficiary, Family} */
    private function lockBoth(User $actor, Beneficiary $beneficiary, Family $family): array
    {
        $beneficiary = $this->lockBeneficiary($actor, $beneficiary);
        $family = $this->lockFamily($actor, $family);

        $this->ensure(! $beneficiary->isArchived(), 'beneficiary_id', 'An archived beneficiary cannot join a family.');
        $this->ensure(! $family->isArchived(), 'family_id', 'An archived family cannot take members.');
        $this->ensure($beneficiary->branch_id === $family->branch_id, 'family_id',
            'The beneficiary and the family are managed by different branches. Move one of them first.');

        return [$beneficiary, $family];
    }

    private function lockBeneficiary(User $actor, Beneficiary $beneficiary): Beneficiary
    {
        $beneficiary = Beneficiary::whereKey($beneficiary->id)->lockForUpdate()->firstOrFail();
        Gate::forUser($actor)->authorize('beneficiaries.view', $beneficiary);
        Gate::forUser($actor)->authorize('families.manage_members', $beneficiary);

        return $beneficiary;
    }

    private function lockFamily(User $actor, Family $family): Family
    {
        $family = Family::whereKey($family->id)->lockForUpdate()->firstOrFail();
        Gate::forUser($actor)->authorize('families.manage_members', $family);

        return $family;
    }

    private function activeMembership(User $actor, Beneficiary $beneficiary): ?FamilyMember
    {
        $member = $beneficiary->activeMembership;

        if ($member !== null) {
            Gate::forUser($actor)->authorize('families.manage_members', $member->family);
        }

        return $member;
    }

    private function ensure(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    private function record(string $event, User $actor, FamilyMember $member, array $details = []): void
    {
        $this->log->changed($event, [
            'actor_id' => $actor->id,
            'entity_type' => 'family_membership',
            'entity_id' => $member->id,
            'family_id' => $member->family_id,
            'beneficiary_id' => $member->beneficiary_id,
            ...$details,
        ]);
    }

    private function transaction(Closure $callback): mixed
    {
        try {
            return DB::transaction($callback);
        } catch (UniqueConstraintViolationException) {
            // The locks normally prevent this; the database has the last word.
            throw ValidationException::withMessages(['beneficiary_id' => 'The family membership was changed by someone else. Reload and try again.']);
        }
    }
}
