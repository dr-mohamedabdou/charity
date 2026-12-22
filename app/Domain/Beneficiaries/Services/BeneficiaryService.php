<?php

namespace App\Domain\Beneficiaries\Services;

use App\Domain\Beneficiaries\Digits;
use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\ManagedRecord;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Branch;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** @extends ManagedRecordService<Beneficiary> */
class BeneficiaryService extends ManagedRecordService
{
    protected function model(): string
    {
        return Beneficiary::class;
    }

    protected function module(): string
    {
        return 'beneficiaries';
    }

    protected function entity(): string
    {
        return 'beneficiary';
    }

    protected function branchChangeRefusal(): string
    {
        return 'End the active family membership before changing the branch, or move the whole family.';
    }

    protected function requiredFields(): array
    {
        return ['beneficiary_code', 'full_name'];
    }

    protected function rules(?ManagedRecord $record): array
    {
        $format = config('beneficiaries.national_id_formats.'.config('beneficiaries.national_id_country'));

        return [
            'beneficiary_code' => ['string', 'max:50', Rule::unique('beneficiaries')->ignore($record?->id)],
            'full_name' => ['string', 'max:255'],
            'national_id' => [
                'string', 'max:30', ...($format === null ? [] : ["regex:{$format}"]),
                Rule::unique('beneficiaries')->ignore($record?->id),
            ],
            'gender' => ['in:male,female'],
            'date_of_birth' => ['date_format:Y-m-d', 'after:1900-01-01', 'before_or_equal:today'],
            'marital_status' => ['in:single,married,divorced,widowed'],
            'occupation' => ['string', 'max:255'],
            'employment_status' => ['string', 'max:100'],
            'monthly_income' => ['numeric', 'decimal:0,2', 'min:0', 'max:999999999999'],
            'education_level' => ['string', 'max:100'],
            'health_notes' => ['string', 'max:5000'],
            'address' => ['string', 'max:1000'],
            'city' => ['string', 'max:100'],
            'district' => ['string', 'max:100'],
            'notes' => ['string', 'max:5000'],
        ];
    }

    protected function normalize(array $attributes): array
    {
        if (is_string($attributes['national_id'] ?? null)) {
            $attributes['national_id'] = self::normalizeNationalId($attributes['national_id']);
        }

        return $attributes;
    }

    public static function normalizeNationalId(string $value): ?string
    {
        $value = preg_replace('/[\s-]+/u', '', Digits::toAscii($value));

        return $value === '' ? null : $value;
    }

    /** Someone who cannot see these fields must not overwrite them or test which numbers exist. */
    protected function authorizeFields(User $actor, array $fields, Branch|ManagedRecord $target): void
    {
        if (array_intersect($fields, Beneficiary::SENSITIVE) !== []) {
            Gate::forUser($actor)->authorize('beneficiaries.view_sensitive', $target);
        }
    }
}
