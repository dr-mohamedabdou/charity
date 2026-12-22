<?php

namespace App\Domain\SocialAssessment\Services;

use App\Domain\SocialAssessment\Models\AssistanceType;
use App\Domain\SocialAssessment\Models\Definition;
use App\Domain\SocialAssessment\SubjectType;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** @extends DefinitionService<AssistanceType> */
class AssistanceTypeService extends DefinitionService
{
    protected function model(): string
    {
        return AssistanceType::class;
    }

    protected function permission(): string
    {
        return 'assistance_types.manage';
    }

    protected function entity(): string
    {
        return 'assistance_type';
    }

    protected function store(Definition $definition, array $attributes): array
    {
        return $this->saveFields($definition, Validator::make($attributes, [
            'code' => $this->codeRules($definition),
            'name' => [...$this->presence($definition), 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'applies_to' => ['sometimes', 'required', Rule::enum(SubjectType::class)],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ])->validate());
    }
}
