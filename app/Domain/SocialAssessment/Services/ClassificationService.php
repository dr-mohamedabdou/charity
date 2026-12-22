<?php

namespace App\Domain\SocialAssessment\Services;

use App\Domain\SocialAssessment\Models\BeneficiaryClassification;
use App\Domain\SocialAssessment\Models\Definition;
use Illuminate\Support\Facades\Validator;

/** @extends DefinitionService<BeneficiaryClassification> */
class ClassificationService extends DefinitionService
{
    protected function model(): string
    {
        return BeneficiaryClassification::class;
    }

    protected function permission(): string
    {
        return 'classifications.manage';
    }

    protected function entity(): string
    {
        return 'classification';
    }

    protected function store(Definition $definition, array $attributes): array
    {
        $data = Validator::make($attributes, [
            'code' => $this->codeRules($definition),
            // Fixed, because current assignments are counted by category.
            'category' => $definition->exists ? ['prohibited'] : ['required', 'string', 'max:100'],
            'name' => [...$this->presence($definition), 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ])->validate();

        if (isset($data['category'])) {
            // "priority" and "Priority" are one category; the first spelling is kept.
            $data['category'] = BeneficiaryClassification::whereRaw('lower(category) = lower(?)', [$data['category']])
                ->value('category') ?? $data['category'];
        }

        return $this->saveFields($definition, $data);
    }
}
