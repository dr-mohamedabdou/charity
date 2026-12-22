<?php

namespace App\Http\Controllers\Beneficiaries;

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Services\BeneficiaryService;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class BeneficiaryController extends Controller
{
    use ListsRecords;

    public function __construct(private readonly BeneficiaryService $beneficiaries) {}

    public function index(Request $request): LengthAwarePaginator
    {
        $filters = $this->filters($request, ['membership' => ['nullable', 'in:member,independent']]);

        return $this->page($request, $this->summaries()
            ->when($filters['membership'] ?? null, fn (Builder $q, string $value) => $value === 'member'
                ? $q->whereHas('activeMembership')
                : $q->whereDoesntHave('activeMembership')),
            $filters, 'beneficiary_code', 'full_name');
    }

    /** Finds by national ID. A POST, because URLs are kept in server logs and browser history. */
    public function lookup(Request $request): LengthAwarePaginator
    {
        $nationalId = $request->validate(['national_id' => ['required', 'string', 'max:50']])['national_id'];

        return $this->page($request, $this->summaries()
            ->where('national_id', BeneficiaryService::normalizeNationalId($nationalId) ?? ''),
            [], 'beneficiary_code', 'full_name');
    }

    public function show(Request $request, Beneficiary $beneficiary): Beneficiary
    {
        return $this->present($request, $beneficiary->load('activeMembership'));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->present($request, $this->beneficiaries->create($request->user(), $request->all())), 201);
    }

    public function update(Request $request, Beneficiary $beneficiary): Beneficiary
    {
        return $this->present($request, $this->beneficiaries->update($request->user(), $beneficiary, $request->all()));
    }

    public function archive(Request $request, Beneficiary $beneficiary): Beneficiary
    {
        return $this->present($request, $this->beneficiaries->archive($request->user(), $beneficiary));
    }

    public function restore(Request $request, Beneficiary $beneficiary): Beneficiary
    {
        return $this->present($request, $this->beneficiaries->restore($request->user(), $beneficiary));
    }

    private function summaries(): Builder
    {
        return Beneficiary::query()
            ->select(['id', 'branch_id', 'beneficiary_code', 'full_name', 'city', 'district', 'status'])
            ->with('activeMembership:id,beneficiary_id,family_id,is_head');
    }

    private function present(Request $request, Beneficiary $beneficiary): Beneficiary
    {
        return Gate::forUser($request->user())->allows('beneficiaries.view_sensitive', $beneficiary)
            ? $beneficiary->makeVisible(Beneficiary::SENSITIVE)
            : $beneficiary;
    }
}
