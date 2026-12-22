<?php

namespace App\Http\Controllers\Beneficiaries;

use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Services\FamilyService;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FamilyController extends Controller
{
    use ListsRecords;

    public function __construct(private readonly FamilyService $families) {}

    public function index(Request $request): LengthAwarePaginator
    {
        $query = Family::query()
            ->select(['id', 'branch_id', 'family_code', 'name', 'city', 'district', 'status'])
            ->withCount('activeMembers');

        return $this->page($request, $query, $this->filters($request), 'family_code', 'name');
    }

    public function show(Family $family): Family
    {
        return $family->loadCount('activeMembers');
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->families->create($request->user(), $request->all()), 201);
    }

    public function update(Request $request, Family $family): Family
    {
        return $this->families->update($request->user(), $family, $request->all());
    }

    public function move(Request $request, Family $family): Family
    {
        return $this->families->moveToBranch($request->user(), $family, $request->all());
    }

    public function archive(Request $request, Family $family): Family
    {
        return $this->families->archive($request->user(), $family);
    }

    public function restore(Request $request, Family $family): Family
    {
        return $this->families->restore($request->user(), $family);
    }
}
