<?php

namespace App\Http\Controllers\Beneficiaries;

use App\Domain\Beneficiaries\Models\Beneficiary;
use App\Domain\Beneficiaries\Models\Family;
use App\Domain\Beneficiaries\Models\FamilyMember;
use App\Domain\Beneficiaries\Services\FamilyMembershipService;
use App\Domain\Identity\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class FamilyMembershipController extends Controller
{
    public function __construct(
        private readonly FamilyMembershipService $memberships,
        private readonly AccessControl $access,
    ) {}

    public function members(Request $request, Family $family): Collection
    {
        return $family->activeMembers()->with($this->beneficiaries($request))->orderByDesc('is_head')->orderBy('started_at')->get();
    }

    public function familyHistory(Request $request, Family $family): Collection
    {
        return $family->memberships()->with($this->beneficiaries($request))->orderByDesc('started_at')->get();
    }

    public function beneficiaryHistory(Request $request, Beneficiary $beneficiary): Collection
    {
        return $beneficiary->memberships()
            ->with(['family' => fn (Relation $query) => $this->reachable($request, $query)->select(['id', 'family_code', 'name'])])
            ->orderByDesc('started_at')->get();
    }

    public function assign(Request $request, Family $family): JsonResponse
    {
        $id = $request->validate(['beneficiary_id' => ['required', 'uuid']])['beneficiary_id'];

        return response()->json($this->memberships->assign(
            $request->user(), $family, Beneficiary::findOrFail($id), $request->all(),
        ), 201);
    }

    public function update(Request $request, Family $family, FamilyMember $membership): FamilyMember
    {
        return $this->memberships->update($request->user(), $membership, $request->all());
    }

    public function changeHead(Request $request, Family $family): Response
    {
        $id = $request->validate(['beneficiary_id' => ['present', 'nullable', 'uuid']])['beneficiary_id'];
        $this->memberships->changeHead($request->user(), $family, $id === null ? null : Beneficiary::findOrFail($id), $request->all());

        return response()->noContent();
    }

    public function end(Request $request, Beneficiary $beneficiary): FamilyMember
    {
        return $this->memberships->end($request->user(), $beneficiary, $request->all());
    }

    public function transfer(Request $request, Beneficiary $beneficiary): JsonResponse
    {
        $id = $request->validate(['family_id' => ['required', 'uuid']])['family_id'];

        return response()->json($this->memberships->transfer(
            $request->user(), $beneficiary, Family::findOrFail($id), $request->all(),
        ), 201);
    }

    /** Names of former members who are now in a branch the user cannot reach are left out. */
    private function beneficiaries(Request $request): array
    {
        return ['beneficiary' => fn (Relation $query) => $this->reachable($request, $query)->select(['id', 'beneficiary_code', 'full_name'])];
    }

    private function reachable(Request $request, Relation $query): Relation
    {
        $this->access->limitToBranches($query->getQuery(), $request->user());

        return $query;
    }
}
