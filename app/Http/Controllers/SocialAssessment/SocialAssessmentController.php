<?php

namespace App\Http\Controllers\SocialAssessment;

use App\Domain\SocialAssessment\AssessmentStatus;
use App\Domain\SocialAssessment\Models\AssessmentValue;
use App\Domain\SocialAssessment\Models\SocialAssessment;
use App\Domain\SocialAssessment\Services\SocialAssessmentService;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SocialAssessmentController extends Controller
{
    use ListsSubjectRecords;

    public function __construct(private readonly SocialAssessmentService $assessments) {}

    /** Lists never include sensitive details. */
    public function index(Request $request): LengthAwarePaginator
    {
        return $this->page($request, SocialAssessment::query(), [
            'status' => [Rule::enum(AssessmentStatus::class)], 'researcher_user_id' => ['uuid'],
        ]);
    }

    public function show(Request $request, SocialAssessment $assessment): array
    {
        return $this->present($request, $assessment);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->present($request, $this->assessments->create($request->user(), $request->all())), 201);
    }

    public function update(Request $request, SocialAssessment $assessment): array
    {
        return $this->present($request, $this->assessments->update($request->user(), $assessment, $request->all()));
    }

    public function complete(Request $request, SocialAssessment $assessment): array
    {
        return $this->present($request, $this->assessments->complete($request->user(), $assessment));
    }

    public function cancel(Request $request, SocialAssessment $assessment): array
    {
        return $this->present($request, $this->assessments->cancel($request->user(), $assessment));
    }

    private function present(Request $request, SocialAssessment $assessment): array
    {
        $sensitive = Gate::forUser($request->user())->allows('social_assessments.view_sensitive', $assessment);

        return [
            ...($sensitive ? $assessment->makeVisible(SocialAssessment::SENSITIVE) : $assessment)->toArray(),
            'corrected_by_assessment_id' => $assessment->corrections()->where('status', AssessmentStatus::Completed)->value('id'),
            ...($sensitive ? ['values' => $this->values($assessment)] : []),
        ];
    }

    /** Questions as they were asked, not as they are now. */
    private function values(SocialAssessment $assessment): array
    {
        return $assessment->values()->with('version', 'criterion')->get()->sortBy('criterion.code')->values()
            ->map(fn (AssessmentValue $value) => [
                'code' => $value->criterion->code,
                ...$value->version->only('version', 'name', 'data_type', 'options', 'is_required', 'weight', 'points_if_yes', 'points_if_no'),
                'answer' => $value->answer(),
                'points' => $value->points,
            ])->all();
    }
}
