<?php

namespace App\Domain\SocialAssessment\Services;

use App\Domain\SocialAssessment\CriterionType;
use App\Domain\SocialAssessment\Models\AssessmentCriterion;
use App\Domain\SocialAssessment\Models\AssessmentCriterionVersion;
use App\Domain\SocialAssessment\Models\Definition;
use App\Domain\SocialAssessment\SubjectType;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Changing what a criterion asks or how it scores adds a version. Assessments already started
 * keep the version they have.
 *
 * @extends DefinitionService<AssessmentCriterion>
 */
class AssessmentCriterionService extends DefinitionService
{
    private const TYPE_SPECIFIC = ['options', 'weight', 'points_if_yes', 'points_if_no'];

    private const VERSIONED = ['name', 'data_type', 'is_required', ...self::TYPE_SPECIFIC];

    protected function model(): string
    {
        return AssessmentCriterion::class;
    }

    protected function permission(): string
    {
        return 'assessment_criteria.manage';
    }

    protected function entity(): string
    {
        return 'assessment_criterion';
    }

    protected function store(Definition $definition, array $attributes): array
    {
        $data = Validator::make($attributes, [
            'code' => $this->codeRules($definition),
            'applies_to' => ['sometimes', 'required', Rule::enum(SubjectType::class)],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ])->validate();

        $current = $definition->exists ? $definition->currentVersion : null;
        $before = $current === null ? [] : $this->normalize([...$current->only(self::VERSIONED), 'data_type' => $current->data_type->value]);
        $after = $this->validateVersion([...$before, ...$this->dropOldTypeSettings($before, $attributes)]);

        $fields = $this->saveFields($definition, $data);

        if ($after === $before) {
            return $fields;
        }

        $version = new AssessmentCriterionVersion;
        $version->forceFill([...$after, 'assessment_criterion_id' => $definition->id, 'version' => ($current->version ?? 0) + 1])->save();

        return [...$fields, ...array_keys(array_filter($after, fn ($value, $key) => ! array_key_exists($key, $before) || $value !== $before[$key], ARRAY_FILTER_USE_BOTH))];
    }

    /** Settings of the old type mean nothing to a new one. */
    private function dropOldTypeSettings(array $before, array $attributes): array
    {
        $changes = Arr::only($attributes, self::VERSIONED);

        return isset($changes['data_type']) && $changes['data_type'] !== ($before['data_type'] ?? null)
            ? [...array_fill_keys(self::TYPE_SPECIFIC, null), ...$changes]
            : $changes;
    }

    private function validateVersion(array $attributes): array
    {
        $points = ['nullable', 'numeric', 'decimal:0,2', 'between:0,100'];
        $data = Validator::make($attributes, [
            'name' => ['required', 'string', 'max:255'],
            'data_type' => ['required', Rule::enum(CriterionType::class)],
            'is_required' => ['nullable', 'boolean'],
            'options' => ['nullable', 'array', 'list', 'min:2', 'max:50'],
            'options.*' => ['array:code,label,points'],
            'options.*.code' => ['required', 'string', 'max:50', 'alpha_dash:ascii', 'distinct:strict'],
            'options.*.label' => ['required', 'string', 'max:255'],
            'options.*.points' => $points,
            'weight' => ['nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'max:100'],
            'points_if_yes' => $points,
            'points_if_no' => $points,
        ])->validate();

        $data = $this->normalize($data);
        [$isSelect, $isBoolean, $isScored] = [$data['data_type'] === 'select', $data['data_type'] === 'boolean', $data['weight'] !== null];
        $optionPoints = array_column($data['options'] ?? [], 'points');
        $given = array_filter($optionPoints, fn ($value) => $value !== null);

        $this->ensure($isSelect === ($data['options'] !== null), 'options', 'Options are needed for a select criterion, and only for that.');
        $this->ensure(! $isScored || $isSelect || $isBoolean, 'weight', 'Only yes/no and select criteria can be scored.');
        $this->ensure(! $isScored || $data['is_required'], 'is_required', 'A scored criterion must be required.');
        $this->ensure($isSelect && $isScored ? count($given) === count($optionPoints) : $given === [], 'options',
            'Give every option points if the criterion has a weight, and none if it does not.');

        foreach (['points_if_yes', 'points_if_no'] as $field) {
            $this->ensure(($isBoolean && $isScored) === ($data[$field] !== null), $field,
                'Points are needed for a yes/no criterion with a weight, and only for that.');
        }

        return $data;
    }

    /** One form for input and stored values, so that they can be compared. */
    private function normalize(array $data): array
    {
        $number = fn ($value) => $value === null ? null : (float) $value;

        return [
            'name' => $data['name'],
            'data_type' => $data['data_type'],
            'is_required' => (bool) ($data['is_required'] ?? false),
            'options' => ($data['options'] ?? null) === null ? null : array_map(fn (array $option) => [
                'code' => $option['code'], 'label' => $option['label'], 'points' => $number($option['points'] ?? null),
            ], $data['options']),
            'weight' => $number($data['weight'] ?? null),
            'points_if_yes' => $number($data['points_if_yes'] ?? null),
            'points_if_no' => $number($data['points_if_no'] ?? null),
        ];
    }
}
