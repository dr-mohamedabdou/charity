<?php

namespace Tests\Feature\SocialAssessment;

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Identity\Models\User;
use App\Domain\SocialAssessment\Models\AssessmentCriterion;
use App\Domain\SocialAssessment\Models\AssistanceType;
use App\Domain\SocialAssessment\Models\BeneficiaryClassification;
use App\Domain\SocialAssessment\Models\ClassificationAssignment;
use App\Domain\SocialAssessment\Models\EligibilityDecision;
use App\Domain\SocialAssessment\Models\SocialAssessment;
use App\Domain\SocialAssessment\Services\AssessmentCriterionService;
use App\Domain\SocialAssessment\Services\AssistanceTypeService;
use App\Domain\SocialAssessment\Services\ClassificationAssignmentService;
use App\Domain\SocialAssessment\Services\ClassificationService;
use App\Domain\SocialAssessment\Services\EligibilityService;
use App\Domain\SocialAssessment\Services\SocialAssessmentService;
use Tests\Feature\Beneficiaries\BeneficiariesTestCase;

/** Tenant A has family F1 and beneficiary P1, both in branch A1. Everything is invented. */
abstract class SocialAssessmentTestCase extends BeneficiariesTestCase
{
    protected Family $family;

    protected Beneficiary $person;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 12:00:00');
        $this->family = $this->family('F1');
        $this->person = $this->beneficiary('P1');
    }

    protected function criterion(string $code, array $attributes = []): AssessmentCriterion
    {
        $criterion = $this->inA(AssessmentCriterionService::class, 'create', ['code' => $code, 'name' => "Question {$code}", 'data_type' => 'text', ...$attributes]);

        return $this->asTenant($this->tenantA, fn () => $criterion->load('currentVersion'));
    }

    protected function classification(string $code, string $category = 'Priority', array $attributes = []): BeneficiaryClassification
    {
        return $this->inA(ClassificationService::class, 'create', ['code' => $code, 'category' => $category, 'name' => "Class {$code}", ...$attributes]);
    }

    protected function supportType(string $code, array $attributes = []): AssistanceType
    {
        return $this->inA(AssistanceTypeService::class, 'create', ['code' => $code, 'name' => "Support {$code}", ...$attributes]);
    }

    protected function startAssessment(array $attributes = [], ?User $actor = null): SocialAssessment
    {
        return $this->inA(SocialAssessmentService::class, 'create', [...$this->aboutFamily($attributes), ...$attributes], actor: $actor);
    }

    protected function answer(SocialAssessment $assessment, array $values, ?User $actor = null): SocialAssessment
    {
        return $this->inA(SocialAssessmentService::class, 'update', ['values' => $values], $assessment, $actor);
    }

    protected function complete(SocialAssessment $assessment, ?User $actor = null): SocialAssessment
    {
        return $this->asTenant($this->tenantA, fn () => $this->app->make(SocialAssessmentService::class)->complete($actor ?? $this->admin, $assessment));
    }

    protected function classify(BeneficiaryClassification $classification, array $attributes = [], ?User $actor = null): ClassificationAssignment
    {
        return $this->inA(ClassificationAssignmentService::class, 'assign', [
            ...$this->aboutFamily($attributes), 'classification_id' => $classification->id, 'reason' => 'Invented reason', ...$attributes,
        ], actor: $actor);
    }

    protected function decide(AssistanceType $type, string $status, array $attributes = [], ?User $actor = null): EligibilityDecision
    {
        return $this->inA(EligibilityService::class, 'decide', [
            ...$this->aboutFamily($attributes), 'assistance_type_id' => $type->id, 'status' => $status, 'rationale' => 'Invented rationale', ...$attributes,
        ], actor: $actor);
    }

    /** Calls a service in tenant A as the administrator, unless another actor is given. */
    protected function inA(string $service, string $method, array $attributes, mixed $record = null, ?User $actor = null): mixed
    {
        return $this->asTenant($this->tenantA, fn () => $this->app->make($service)
            ->{$method}(...array_filter([$actor ?? $this->admin, $record]), attributes: $attributes));
    }

    private function aboutFamily(array $attributes): array
    {
        return isset($attributes['beneficiary_id']) ? [] : ['family_id' => $this->family->id];
    }
}
