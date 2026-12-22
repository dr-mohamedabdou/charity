<?php

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Models\FinancialCategory;
use App\Domain\SocialAssessment\Models\Definition;
use App\Domain\SocialAssessment\Services\DefinitionService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** @extends DefinitionService<FinancialCategory> */
class CategoryService extends DefinitionService
{
    protected function model(): string
    {
        return FinancialCategory::class;
    }

    protected function permission(): string
    {
        return 'financial_categories.manage';
    }

    protected function entity(): string
    {
        return 'financial_category';
    }

    protected function store(Definition $definition, array $attributes): array
    {
        return $this->saveFields($definition, Validator::make($attributes, [
            'code' => $this->codeRules($definition),
            'name' => [...$this->presence($definition), 'string', 'max:255'],
            'direction' => $definition->exists ? ['prohibited'] : ['required', Rule::in(['income', 'expense'])],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ])->validate());
    }
}
