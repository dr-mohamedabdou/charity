<?php

namespace App\Http\Controllers\Assistance;

use App\Domain\Assistance\Models\Allocation;
use App\Domain\Assistance\Models\AllocationRelease;
use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Assistance\Models\Distribution;
use App\Domain\Assistance\Services\AllocationService;
use App\Domain\Assistance\Services\DistributionService;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Allocations and deliveries of a request. */
class DeliveryController extends Controller
{
    public function allocations(Request $request, AssistanceRequest $assistanceRequest): Collection
    {
        return Allocation::where('assistance_request_id', $assistanceRequest->id)->with('request', 'releases')->orderBy('created_at')->orderBy('id')->get()
            ->each(fn (Allocation $allocation) => $this->present($request, $allocation));
    }

    public function allocate(Request $request, AssistanceRequest $assistanceRequest, AllocationService $service): JsonResponse
    {
        return response()->json($this->present($request, $service->allocate($request->user(), $assistanceRequest, $request->all())), 201);
    }

    public function release(Request $request, Allocation $allocation, AllocationService $service): Allocation
    {
        return $this->present($request, $service->release($request->user(), $allocation, $request->all()));
    }

    public function distributions(AssistanceRequest $assistanceRequest): Collection
    {
        return Distribution::where('assistance_request_id', $assistanceRequest->id)->with('items', 'payment.reversal')->orderBy('created_at')->orderBy('id')->get();
    }

    public function deliver(Request $request, AssistanceRequest $assistanceRequest, DistributionService $service): JsonResponse
    {
        return response()->json($service->deliver($request->user(), $assistanceRequest, $request->all()), 201);
    }

    public function reverse(Request $request, Distribution $distribution, DistributionService $service): Distribution
    {
        return $service->reverse($request->user(), $distribution, $request->all());
    }

    private function present(Request $request, Allocation $allocation): Allocation
    {
        $allocation->loadMissing('releases');

        if (Gate::forUser($request->user())->any(['assistance_requests.view_sensitive', 'assistance_allocations.manage'], [$allocation])) {
            $allocation->makeVisible(Allocation::SENSITIVE)->releases->makeVisible(AllocationRelease::SENSITIVE);
        }

        return $allocation;
    }
}
