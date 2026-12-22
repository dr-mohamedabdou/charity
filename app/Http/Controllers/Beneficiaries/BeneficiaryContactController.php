<?php

namespace App\Http\Controllers\Beneficiaries;

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\BeneficiaryContact;
use App\Domain\Beneficiaries\Services\BeneficiaryContactService;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class BeneficiaryContactController extends Controller
{
    public function __construct(private readonly BeneficiaryContactService $contacts) {}

    public function index(Beneficiary $beneficiary): Collection
    {
        return $beneficiary->contacts()->orderByDesc('is_primary')->orderBy('created_at')->get();
    }

    public function store(Request $request, Beneficiary $beneficiary): JsonResponse
    {
        return response()->json($this->contacts->add($request->user(), $beneficiary, $request->all()), 201);
    }

    public function update(Request $request, Beneficiary $beneficiary, BeneficiaryContact $contact): BeneficiaryContact
    {
        return $this->contacts->update($request->user(), $contact, $request->all());
    }

    public function destroy(Request $request, Beneficiary $beneficiary, BeneficiaryContact $contact): Response
    {
        $this->contacts->remove($request->user(), $contact);

        return response()->noContent();
    }
}
