<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Services\ReportService;
use App\Domain\Finance\TransactionType;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/** The service authorizes every report. */
class FinancialReportController extends Controller
{
    public function __construct(private readonly ReportService $reports) {}

    public function statement(Request $request, FinancialAccount $account): array
    {
        return $this->reports->statement($request->user(), $account, $request->query());
    }

    public function balances(Request $request): array
    {
        return $this->reports->balances($request->user(), $request->query());
    }

    public function income(Request $request): array
    {
        return $this->reports->entries($request->user(), TransactionType::Income, $request->query());
    }

    public function expenses(Request $request): array
    {
        return $this->reports->entries($request->user(), TransactionType::Expense, $request->query());
    }

    public function assistancePayments(Request $request): array
    {
        return $this->reports->assistancePayments($request->user(), $request->query());
    }

    public function summary(Request $request): array
    {
        return $this->reports->summary($request->user(), $request->query());
    }
}
