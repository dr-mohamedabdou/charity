<?php

namespace App\Http\Controllers\SocialAssessment;

use App\Domain\SocialAssessment\Models\ClassificationAssignment;
use App\Domain\SocialAssessment\Services\ClassificationAssignmentService;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClassificationAssignmentController extends Controller
{
    use ListsSubjectRecords;

    public function __construct(private readonly ClassificationAssignmentService $assignments) {}

    public function index(Request $request): LengthAwarePaginator
    {
        $query = ClassificationAssignment::query()->when($request->boolean('current'), fn ($q) => $q->whereNull('effective_to'));

        return $this->page($request, $query, ['classification_id' => ['uuid']]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->assignments->assign($request->user(), $request->all()), 201);
    }

    public function end(Request $request, ClassificationAssignment $assignment): ClassificationAssignment
    {
        return $this->assignments->end($request->user(), $assignment, $request->all());
    }
}
