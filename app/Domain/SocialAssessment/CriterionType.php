<?php

namespace App\Domain\SocialAssessment;

enum CriterionType: string
{
    case Text = 'text';
    case Number = 'number';
    case Boolean = 'boolean';
    case Select = 'select';

    /** The assessment_values column that holds an answer of this type. */
    public function column(): string
    {
        return $this === self::Select ? 'value_option' : "value_{$this->value}";
    }
}
