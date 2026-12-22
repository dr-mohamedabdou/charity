<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Finance\TransactionStatus;
use Illuminate\Http\Request;

trait PresentsTransactions
{
    /** Whether it was reversed is worked out: the original itself never changes. */
    private function presentTransaction(Request $request, FinancialTransaction $transaction): array
    {
        $reversal = $transaction->reversal;

        if ($request->user()->can(TransactionService::VIEW_SENSITIVE)) {
            $transaction->makeVisible(['counterparty_name', 'reversal_reason']);
        }

        return [
            ...$transaction->attributesToArray(),
            // All that finance sees of the assistance.
            'assistance_request_number' => $transaction->distribution?->request->request_number,
            'is_reversed' => $reversal?->status === TransactionStatus::Posted,
            'reversal' => $reversal?->only('id', 'status', 'transaction_number'),
        ];
    }
}
