<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Documents\Models\Document;
use App\Domain\Documents\Services\DocumentAccess;
use App\Domain\Documents\Services\DocumentKeeping;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DocumentKeepingController extends Controller
{
    public function __construct(private readonly DocumentKeeping $keeping, private readonly DocumentAccess $documents) {}

    public function remove(Request $request, Document $document): array
    {
        $this->keeping->remove($request->user(), $document);

        return $this->documents->describe($request->user(), $document);
    }

    public function restore(Request $request, Document $document): array
    {
        $this->keeping->restore($request->user(), $document);

        return $this->documents->describe($request->user(), $document);
    }

    public function requestDeletion(Request $request, Document $document): array
    {
        $this->keeping->requestDeletion($request->user(), $document, $request->all());

        return $this->documents->describe($request->user(), $document);
    }

    public function confirmDeletion(Request $request, Document $document): array
    {
        $this->keeping->confirmDeletion($request->user(), $document, $request->all());

        return $this->documents->describe($request->user(), $document);
    }

    public function declineDeletion(Request $request, Document $document): array
    {
        $this->keeping->declineDeletion($request->user(), $document, $request->all());

        return $this->documents->describe($request->user(), $document);
    }

    public function deletionRequests(Request $request): LengthAwarePaginator
    {
        return $this->keeping->deletionRequests($request->user());
    }

    public function pastPeriod(Request $request): LengthAwarePaginator
    {
        return $this->keeping->pastPeriod($request->user());
    }

    public function holds(Request $request, FinancialTransaction $transaction): array
    {
        return $this->keeping->holds($request->user(), $transaction);
    }

    public function hold(Request $request, FinancialTransaction $transaction): array
    {
        return $this->keeping->hold($request->user(), $transaction, $request->all());
    }

    public function periods(Request $request): array
    {
        return $this->keeping->periods($request->user());
    }

    public function setPeriod(Request $request): JsonResponse
    {
        return response()->json($this->keeping->setPeriod($request->user(), $request->all()), 201);
    }
}
