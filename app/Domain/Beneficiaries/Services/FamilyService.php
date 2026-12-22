<?php

namespace App\Domain\Beneficiaries\Services;

use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Models\ManagedRecord;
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
