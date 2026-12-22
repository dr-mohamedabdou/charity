<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\Models\FinancialCategory;
use App\Domain\Finance\Services\CategoryService;
use App\Domain\Finance\Services\TransactionService;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class FinancialCategoryController extends Controller
{
    public function index(Request $request): Collection
    {
        abort_unless(Gate::forUser($request->user())->any([
            TransactionService::VIEW, 'financial_categories.manage', 'financial_transactions.record_income', 'financial_transactions.record_expense',
        ]), 403);

        return FinancialCategory::orderBy('direction')->orderBy('code')->get();
    }

    public function store(Request $request, CategoryService $service): JsonResponse
    {
        return response()->json($service->create($request->user(), $request->all()), 201);
    }

    public function update(Request $request, FinancialCategory $category, CategoryService $service): FinancialCategory
    {
        return $service->update($request->user(), $category, $request->all());
    }
}
