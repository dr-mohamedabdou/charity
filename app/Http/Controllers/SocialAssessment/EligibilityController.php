<?php

namespace App\Http\Controllers\SocialAssessment;

use App\Domain\SocialAssessment\EligibilityStatus;
use App\Domain\SocialAssessment\Models\EligibilityDecision;
use App\Domain\SocialAssessment\Services\EligibilityService;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EligibilityController extends Controller
{
    use ListsSubjectRecords;

    public function index(Request $request, TenantContext $context): LengthAwarePaginator
    {
        $today = now($context->current()->timezone)->toDateString();
        $query = EligibilityDecision::query()->when($request->boolean('current'), fn ($q) => $q->currentOn($today));

        return $this->page($request, $query, ['assistance_type_id' => ['uuid'], 'status' => [Rule::enum(EligibilityStatus::class)]]);
    }

    public function store(Request $request, EligibilityService $eligibility): JsonResponse
    {
        return response()->json($eligibility->decide($request->user(), $request->all()), 201);
    }
}
