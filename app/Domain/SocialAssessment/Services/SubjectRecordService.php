<?php

namespace App\Domain\SocialAssessment\Services;

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Models\ManagedRecord;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\SocialAssessment\Models\SubjectRecord;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * Work on records about a family or beneficiary. The subject is locked first, so that two
 * decisions about it wait for each other and it cannot change branch meanwhile.
 */
abstract class SubjectRecordService
{
    use ChecksInput;

    public function __construct(
        protected readonly AccessControl $access,
        protected readonly TenantContext $context,
        private readonly SecurityLog $log,
    ) {}

    /** The subject named by family_id or beneficiary_id. */
    protected function subjectFrom(User $actor, string $permission, array $attributes): ManagedRecord
    {
        Gate::forUser($actor)->authorize($permission);

        $ids = Validator::make($attributes, [
            'family_id' => ['required_without:beneficiary_id', 'prohibits:beneficiary_id', 'nullable', 'uuid'],
            'beneficiary_id' => ['nullable', 'uuid'],
        ])->validate();

        $subject = isset($ids['family_id']) ? new Family : new Beneficiary;

        return $this->lockSubject($actor, $permission, $subject->forceFill(['id' => $ids['family_id'] ?? $ids['beneficiary_id'] ?? null]));
    }

    protected function lockSubject(User $actor, string $permission, ManagedRecord $subject, bool $allowArchived = false): ManagedRecord
    {
        $subject = $subject->newQuery()->whereKey($subject->id)->lockForUpdate()->firstOrFail();
        Gate::forUser($actor)->authorize($permission, $subject);
        $this->ensure($allowArchived || ! $subject->isArchived(), 'subject', 'This family or beneficiary is archived.');

        return $subject;
    }

    protected function saveFor(ManagedRecord $subject, SubjectRecord $record, array $attributes): void
    {
        $record->forceFill([...$record::subjectKey($subject), ...$attributes])->save();
        // PostgreSQL has filled in the branch.
        $record->refresh();
    }

    /** Dates are the charity's own, not UTC, and never in the future. */
    protected function pastDate(): array
    {
        return ['nullable', 'date_format:Y-m-d', 'after:1900-01-01', "before_or_equal:{$this->today()}"];
    }

    protected function today(): string
    {
        return now($this->context->current()->timezone)->toDateString();
    }

    /** IDs, statuses and field names only: never reasons, answers or scores. */
    protected function record(string $event, User $actor, SubjectRecord $record, array $details = []): void
    {
        $this->log->changed($event, [
            'actor_id' => $actor->id,
            'entity_type' => strtok($event, '.'),
            'entity_id' => $record->id,
            ...array_filter($record->only('family_id', 'beneficiary_id')),
            ...$details,
        ]);
    }
}
