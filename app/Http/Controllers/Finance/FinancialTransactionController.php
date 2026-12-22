<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Finance\TransactionType;
use App\Domain\Identity\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FinancialTransactionController extends Controller
{
    public function __construct(private readonly TransactionService $service, private readonly AccessControl $access) {}

    /** Those of the accounts that the user can reach. */
    public function index(Request $request): LengthAwarePaginator
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::enum(TransactionStatus::class)], 'type' => ['sometimes', Rule::enum(TransactionType::class)],
            'account_id' => ['sometimes', 'uuid'], 'from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        return FinancialTransaction::touching($this->reachable($request))
            ->where(array_intersect_key($filters, ['status' => 1, 'type' => 1]))
            ->when($filters['account_id'] ?? null, fn (Builder $query, string $id) => $query->touching(FinancialAccount::whereKey($id)))
            ->when($filters['from'] ?? null, fn (Builder $query, string $date) => $query->where('transaction_date', '>=', $date))
            ->when($filters['to'] ?? null, fn (Builder $query, string $date) => $query->where('transaction_date', '<=', $date))
            ->orderByDesc('transaction_date')->orderByDesc('created_at')->orderBy('id')->paginate(50);
    }

    public function show(Request $request, FinancialTransaction $transaction): FinancialTransaction
    {
        abort_unless(FinancialTransaction::whereKey($transaction->id)->touching($this->reachable($request))->exists(), 403);

        return $transaction;
    }

    public function update(Request $request, FinancialTransaction $transaction): FinancialTransaction
    {
        return $this->service->update($request->user(), $transaction, $request->all());
    }

    public function post(Request $request, FinancialTransaction $transaction): FinancialTransaction
    {
        return $this->service->post($request->user(), $transaction, $request->all());
    }

    public function cancel(Request $request, FinancialTransaction $transaction): FinancialTransaction
    {
        return $this->service->cancel($request->user(), $transaction);
    }

    private function reachable(Request $request): Builder
    {
        return $this->access->limitToBranches(FinancialAccount::query(), $request->user())
            ->openTo($request->user(), TransactionService::VIEW, $this->access);
    }
}
