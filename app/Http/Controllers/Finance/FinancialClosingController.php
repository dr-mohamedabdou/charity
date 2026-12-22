<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\Services\ClosingService;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinancialClosingController extends Controller
{
    public function __construct(private readonly ClosingService $service) {}

    public function index(Request $request): Collection
    {
        return $this->service->history($request->user());
    }

    public function close(Request $request): JsonResponse
    {
        return response()->json($this->service->close($request->user(), $request->all()), 201);
    }

    public function reopen(Request $request): JsonResponse
    {
        return response()->json($this->service->reopen($request->user(), $request->all()), 201);
    }
}
