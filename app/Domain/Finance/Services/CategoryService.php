<?php

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Models\FinancialCategory;
use App\Domain\Finance\Models\FinancialSetup;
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
        $data = Validator::make($attributes, [
            'code' => $this->codeRules($definition),
            'name' => [...$this->presence($definition), 'string', 'max:255'],
            'direction' => $definition->exists ? ['prohibited'] : ['required', Rule::in(['income', 'expense'])],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ])->validate();
        $isEnding = $definition->exists && ! filter_var($data['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $this->ensure(! $isEnding || FinancialSetup::where(fn ($either) => $either->where('assistance_category_id', $definition->id)->orWhere('refund_category_id', $definition->id))->doesntExist(),
            'is_active', 'Payments of assistance need this category.');

        return $this->saveFields($definition, $data);
    }
}
