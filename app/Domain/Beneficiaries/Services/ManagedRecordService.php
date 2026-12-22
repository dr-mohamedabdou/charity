<?php

namespace App\Domain\Beneficiaries\Services;

use App\Domain\Beneficiaries\Models\ManagedRecord;
use App\Domain\Beneficiaries\RecordStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\Tenancy\Models\Branch;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates and changes families and beneficiaries on behalf of an actor, checking the
 * actor's permission and branch each time.
 *
 * @template TRecord of ManagedRecord
 */
abstract class ManagedRecordService
{
    public function __construct(private readonly SecurityLog $log) {}

    /** @return class-string<TRecord> */
    abstract protected function model(): string;

    /** The permission module, such as "families". */
    abstract protected function module(): string;

    /** The name used in the log, such as "family". */
    abstract protected function entity(): string;

    /** Why the branch of a record with an active membership cannot simply be edited. */
    abstract protected function branchChangeRefusal(): string;

    /** Validation rules by field, without "required" or "sometimes". */
    abstract protected function rules(?ManagedRecord $record): array;

    /** @return list<string> */
    abstract protected function requiredFields(): array;

    protected function normalize(array $attributes): array
    {
        return $attributes;
    }

    /** A further check on which fields the actor may set. */
    protected function authorizeFields(User $actor, array $fields, Branch|ManagedRecord $target): void {}

    /** @return TRecord */
    public function create(User $actor, array $attributes): ManagedRecord
    {
        Gate::forUser($actor)->authorize("{$this->module()}.create");

        $branch = $this->branch(Validator::make($attributes, ['branch_id' => ['required', 'uuid']])->validate()['branch_id']);
        Gate::forUser($actor)->authorize("{$this->module()}.create", $branch);

        $data = $this->validate($attributes, null);
        $this->authorizeFields($actor, array_keys($data), $branch);

        return $this->transaction(function () use ($actor, $branch, $data) {
            $record = new ($this->model())($data);
            $record->forceFill(['branch_id' => $branch->id])->save();
            $this->record('created', $actor, $record, ['branch_id' => $branch->id]);

            return $record;
        });
    }

    /**
     * Changes details, status or branch. Archived records must be restored first.
     *
     * @return TRecord
     */
    public function update(User $actor, ManagedRecord $record, array $attributes): ManagedRecord
    {
        return $this->transaction(function () use ($actor, $record, $attributes) {
            $record = $this->lock($record);
            Gate::forUser($actor)->authorize("{$this->module()}.update", $record);
            $this->ensure(! $record->isArchived(), 'status', 'An archived record cannot be changed.');

            $data = $this->validate($attributes, $record);
            $this->authorizeFields($actor, array_keys($data), $record);

            $changes = Validator::make($attributes, [
                'branch_id' => ['sometimes', 'required', 'uuid'],
                'status' => ['sometimes', 'required', 'in:active,inactive'],
            ])->validate();

            if (isset($changes['branch_id']) && $changes['branch_id'] !== $record->branch_id) {
                Gate::forUser($actor)->authorize("{$this->module()}.update", $this->branch($changes['branch_id']));
                // A family and its active members always share a branch; PostgreSQL enforces it.
                $this->ensureNoActiveMembership($record, 'branch_id', $this->branchChangeRefusal());
            }

            $before = $record->only('branch_id', 'status');
            $record->forceFill([...$data, ...$changes])->save();

            if ($fields = array_values(array_diff(array_keys($record->getChanges()), ['updated_at']))) {
                $this->record('updated', $actor, $record, [
                    // Values are logged only where they identify no one.
                    'fields' => $fields,
                    'before' => array_intersect_key($before, array_flip($fields)),
                    'after' => $record->only(array_intersect(array_keys($before), $fields)),
                ]);
            }

            return $record;
        });
    }

    /** @return TRecord */
    public function archive(User $actor, ManagedRecord $record): ManagedRecord
    {
        return $this->changeArchived($actor, $record, true);
    }

    /** @return TRecord */
    public function restore(User $actor, ManagedRecord $record): ManagedRecord
    {
        return $this->changeArchived($actor, $record, false);
    }

    private function changeArchived(User $actor, ManagedRecord $record, bool $archive): ManagedRecord
    {
        return $this->transaction(function () use ($actor, $record, $archive) {
            $record = $this->lock($record);
            Gate::forUser($actor)->authorize("{$this->module()}.archive", $record);

            if ($record->isArchived() === $archive) {
                return $record;
            }

            if ($archive) {
                $this->ensureNoActiveMembership($record, 'status', 'End the active family membership before archiving.');
            }

            $record->forceFill(['status' => $archive ? RecordStatus::Archived : RecordStatus::Active])->save();
            $this->record($archive ? 'archived' : 'restored', $actor, $record);

            return $record;
        });
    }

    private function validate(array $attributes, ?ManagedRecord $record): array
    {
        $required = $this->requiredFields();
        $rules = [];

        foreach ($this->rules($record) as $field => $fieldRules) {
            $presence = in_array($field, $required, true) ? ['required'] : ['nullable'];
            $rules[$field] = [...($record === null ? [] : ['sometimes']), ...$presence, ...$fieldRules];
        }

        return Validator::make($this->normalize($attributes), $rules)->validate();
    }

    /** Waits for other changes to this record, then reads it again. */
    protected function lock(ManagedRecord $record): ManagedRecord
    {
        return $record->newQuery()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
    }

    protected function branch(string $id): Branch
    {
        // The same answer whether the branch is missing or belongs to another tenant.
        return Branch::find($id) ?? throw new AuthorizationException;
    }

    private function ensureNoActiveMembership(ManagedRecord $record, string $field, string $message): void
    {
        $this->ensure($record->memberships()->whereNull('ended_at')->doesntExist(), $field, $message);
    }

    protected function ensure(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    protected function record(string $event, User $actor, ManagedRecord $record, array $details = []): void
    {
        $this->log->changed("{$this->entity()}.{$event}", [
            'actor_id' => $actor->id, 'entity_type' => $this->entity(), 'entity_id' => $record->id, ...$details,
        ]);
    }

    protected function transaction(Closure $callback): ManagedRecord
    {
        try {
            return DB::transaction($callback);
        } catch (UniqueConstraintViolationException $e) {
            // Someone else saved the same value after it was validated.
            $field = Str::contains($e->getPrevious()?->getMessage() ?? '', 'national_id') ? 'national_id' : "{$this->entity()}_code";

            throw ValidationException::withMessages([$field => __('validation.unique', ['attribute' => str_replace('_', ' ', $field)])]);
        }
    }
}
