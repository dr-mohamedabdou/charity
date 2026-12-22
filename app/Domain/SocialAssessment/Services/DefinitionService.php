<?php

namespace App\Domain\SocialAssessment\Services;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\SocialAssessment\Models\Definition;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;

/**
 * Creates and changes organization-wide definitions on behalf of an actor, who needs the
 * permission and organization-wide access.
 *
 * @template TDefinition of Definition
 */
abstract class DefinitionService
{
    use ChecksInput;

    public function __construct(private readonly TenantContext $context, private readonly SecurityLog $log) {}

    /** @return class-string<TDefinition> */
    abstract protected function model(): string;

    abstract protected function permission(): string;

    /** The name used in the log. */
    abstract protected function entity(): string;

    /** Checks the input and saves it, returning the names of the fields that changed. */
    abstract protected function store(Definition $definition, array $attributes): array;

    /** @return TDefinition */
    public function create(User $actor, array $attributes): Definition
    {
        $definition = new ($this->model());
        $definition->tenant_id = $this->context->id();

        return $this->save($actor, $definition, $attributes);
    }

    /** @return TDefinition */
    public function update(User $actor, Definition $definition, array $attributes): Definition
    {
        return $this->save($actor, $definition, $attributes);
    }

    private function save(User $actor, Definition $definition, array $attributes): Definition
    {
        Gate::forUser($actor)->authorize($this->permission(), $definition);

        return $this->transaction(function () use ($actor, $definition, $attributes) {
            $isNew = ! $definition->exists;

            if (! $isNew) {
                $definition = $definition->newQuery()->whereKey($definition->id)->lockForUpdate()->firstOrFail();
            }

            $fields = $this->store($definition, $attributes);

            if ($fields !== []) {
                $this->log->changed($this->entity().($isNew ? '.created' : '.updated'), [
                    'actor_id' => $actor->id, 'entity_type' => $this->entity(), 'entity_id' => $definition->id, 'fields' => $fields,
                ]);
            }

            return $definition->refresh();
        }, 'code', 'This code is already used.');
    }

    /** The code is set once, because it identifies the definition. */
    protected function codeRules(Definition $definition): array
    {
        return $definition->exists ? ['prohibited'] : ['required', 'string', 'max:50', 'alpha_dash:ascii'];
    }

    /** "required" for something new, "sometimes" for a change. */
    protected function presence(Definition $definition): array
    {
        return $definition->exists ? ['sometimes', 'required'] : ['required'];
    }

    /** @return list<string> */
    protected function saveFields(Definition $definition, array $data): array
    {
        $isNew = ! $definition->exists;
        $definition->fill($data)->save();

        return $isNew ? array_keys($data) : array_values(array_diff(array_keys($definition->getChanges()), ['updated_at']));
    }
}
