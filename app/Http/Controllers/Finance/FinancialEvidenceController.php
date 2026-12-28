<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Documents\Models\Document;
use App\Domain\Documents\Services\DocumentAccess;
use App\Domain\Documents\Services\DocumentDecisions;
use App\Domain\Documents\Services\EvidenceRequirements;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinancialEvidenceController extends Controller
{
    public function __construct(
        private readonly DocumentDecisions $decisions,
        private readonly DocumentAccess $documents,
        private readonly EvidenceRequirements $requirements,
    ) {}

    public function accept(Request $request, Document $document): array
    {
        $this->decisions->accept($request->user(), $document, $request->all());

        return $this->documents->describe($request->user(), $document);
    }

    public function reject(Request $request, Document $document): array
    {
        $this->decisions->reject($request->user(), $document, $request->all());

        return $this->documents->describe($request->user(), $document);
    }

    public function withdraw(Request $request, Document $document): array
    {
        $this->decisions->withdraw($request->user(), $document, $request->all());

        return $this->documents->describe($request->user(), $document);
    }

    public function show(Request $request, FinancialTransaction $transaction): array
    {
        return $this->requirements->of($request->user(), $transaction);
    }

    public function missing(Request $request): LengthAwarePaginator
    {
        return $this->requirements->missing($request->user());
    }

    public function rules(Request $request): array
    {
        return $this->requirements->rules($request->user());
    }

    public function addRule(Request $request): JsonResponse
    {
        return response()->json($this->requirements->addRule($request->user(), $request->all()), 201);
    }
}
