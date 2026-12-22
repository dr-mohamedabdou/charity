<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\Services\SetupService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinancialSetupController extends Controller
{
    public function __construct(private readonly SetupService $service) {}

    /** An empty object until the organization is set up. */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->service->show($request->user()));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->service->setUp($request->user(), $request->all()), 201);
    }
}
