<?php

namespace App\Domain\Beneficiaries\Services;

use App\Domain\Beneficiaries\ContactType;
use App\Domain\Beneficiaries\Digits;
use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\BeneficiaryContact;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Manages a beneficiary's contacts on behalf of an actor. At most one is primary. */
class BeneficiaryContactService
{
    public function __construct(private readonly SecurityLog $log) {}

    public function add(User $actor, Beneficiary $beneficiary, array $attributes): BeneficiaryContact
    {
        return $this->save($actor, $beneficiary, new BeneficiaryContact, $attributes, 'added');
    }

    public function update(User $actor, BeneficiaryContact $contact, array $attributes): BeneficiaryContact
    {
        return $this->save($actor, $contact->beneficiary, $contact, $attributes, 'updated');
    }

    public function remove(User $actor, BeneficiaryContact $contact): void
    {
        DB::transaction(function () use ($actor, $contact) {
            $this->lock($actor, $contact->beneficiary);
            $contact->delete();
            $this->record('removed', $actor, $contact);
        });
    }

    private function save(User $actor, Beneficiary $beneficiary, BeneficiaryContact $contact, array $attributes, string $event): BeneficiaryContact
    {
        return DB::transaction(function () use ($actor, $beneficiary, $contact, $attributes, $event) {
            $beneficiary = $this->lock($actor, $beneficiary);
            $contact->fill($this->validate($contact, $attributes));

            if ($contact->is_primary) {
                $beneficiary->contacts()->where('is_primary', true)
                    ->when($contact->exists, fn ($query) => $query->whereKeyNot($contact->id))
                    ->update(['is_primary' => false]);
            }

            $contact->beneficiary_id = $beneficiary->id;
            $contact->save();
            $this->record($event, $actor, $contact);

            return $contact;
        });
    }

    private function validate(BeneficiaryContact $contact, array $attributes): array
    {
        // A change of type or value is checked together with the part that stays.
        $attributes += $contact->exists
            ? ['contact_type' => $contact->contact_type->value, 'contact_value' => $contact->contact_value]
            : [];

        if (is_string($attributes['contact_value'] ?? null)) {
            $attributes['contact_value'] = match ($attributes['contact_type'] ?? null) {
                'mobile', 'phone' => Digits::toAscii(trim($attributes['contact_value'])),
                default => trim($attributes['contact_value']),
            };
        }

        return Validator::make($attributes, [
            'contact_type' => ['required', Rule::enum(ContactType::class)],
            'contact_value' => ['required', 'string', 'max:255', ...match ($attributes['contact_type'] ?? null) {
                'mobile', 'phone' => ['regex:/\A\+?[0-9][0-9 ()-]{3,29}\z/'],
                'email' => ['email'],
                default => [],
            }],
            'is_primary' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ])->validate();
    }

    private function lock(User $actor, Beneficiary $beneficiary): Beneficiary
    {
        $beneficiary = Beneficiary::whereKey($beneficiary->id)->lockForUpdate()->firstOrFail();
        Gate::forUser($actor)->authorize('beneficiary_contacts.manage', $beneficiary);

        if ($beneficiary->isArchived()) {
            throw ValidationException::withMessages(['beneficiary' => 'An archived record cannot be changed.']);
        }

        return $beneficiary;
    }

    private function record(string $event, User $actor, BeneficiaryContact $contact): void
    {
        $this->log->changed("beneficiary_contact.{$event}", [
            'actor_id' => $actor->id,
            'entity_type' => 'beneficiary_contact',
            'entity_id' => $contact->id,
            'beneficiary_id' => $contact->beneficiary_id,
        ]);
    }
}
