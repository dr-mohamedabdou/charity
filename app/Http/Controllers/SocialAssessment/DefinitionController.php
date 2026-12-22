<?php

namespace App\Http\Controllers\SocialAssessment;

use App\Domain\SocialAssessment\Models\AssessmentCriterion;
use App\Domain\SocialAssessment\Models\AssistanceType;
use App\Domain\SocialAssessment\Models\BeneficiaryClassification;
use App\Domain\SocialAssessment\Services\AssessmentCriterionService;
use App\Domain\SocialAssessment\Services\AssistanceTypeService;
use App\Domain\SocialAssessment\Services\ClassificationService;
use App\Http\Controllers\Controller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** What an organization sets up once: criteria, classifications and types of support. */
class DefinitionController extends Controller
{
    public function criteria(Request $request): Collection
    {
        $this->authorizeAny($request, ['social_assessments.view', 'assessment_criteria.manage']);

        return AssessmentCriterion::with('currentVersion')->orderBy('code')->get();
    }

    public function criterionVersions(Request $request, AssessmentCriterion $criterion): Collection
    {
        $this->authorizeAny($request, ['social_assessments.view', 'assessment_criteria.manage']);

        return $criterion->versions()->orderByDesc('version')->get();
    }

    public function storeCriterion(Request $request, AssessmentCriterionService $service): JsonResponse
    {
        return response()->json($service->create($request->user(), $request->all())->load('currentVersion'), 201);
    }

    public function updateCriterion(Request $request, AssessmentCriterion $criterion, AssessmentCriterionService $service): AssessmentCriterion
    {
        return $service->update($request->user(), $criterion, $request->all())->load('currentVersion');
    }

    public function classifications(Request $request): Collection
    {
        $this->authorizeAny($request, ['classifications.view', 'classifications.assign', 'classifications.manage']);

        return BeneficiaryClassification::orderBy('category')->orderBy('code')->get();
    }

    public function storeClassification(Request $request, ClassificationService $service): JsonResponse
    {
        return response()->json($service->create($request->user(), $request->all()), 201);
    }

    public function updateClassification(Request $request, BeneficiaryClassification $classification, ClassificationService $service): BeneficiaryClassification
    {
        return $service->update($request->user(), $classification, $request->all());
    }

    public function assistanceTypes(Request $request): Collection
    {
        $this->authorizeAny($request, ['eligibility.view', 'eligibility.record', 'assistance_types.manage']);

        return AssistanceType::orderBy('code')->get();
    }

    public function storeAssistanceType(Request $request, AssistanceTypeService $service): JsonResponse
    {
        return response()->json($service->create($request->user(), $request->all()), 201);
    }

    public function updateAssistanceType(Request $request, AssistanceType $type, AssistanceTypeService $service): AssistanceType
    {
        return $service->update($request->user(), $type, $request->all());
    }

    private function authorizeAny(Request $request, array $permissions): void
    {
        if (! Gate::forUser($request->user())->any($permissions)) {
            throw new AuthorizationException;
        }
    }
}
