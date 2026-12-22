<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Assistance\Quantity;
use App\Domain\Finance\AccountType;
use App\Domain\Finance\Models\AccountAssignment;
use App\Domain\Finance\Models\FinancialAccount;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Finance\Services\AccountService;
use App\Domain\Finance\Services\TransactionService;
use App\Domain\Finance\TransactionStatus;
use App\Domain\Identity\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class FinancialAccountController extends Controller
{
    use PresentsTransactions;

    public function __construct(private readonly AccountService $service, private readonly AccessControl $access) {}

    public function index(Request $request): LengthAwarePaginator
    {
        $filters = $request->validate([
            'type' => ['sometimes', Rule::enum(AccountType::class)], 'branch_id' => ['sometimes', 'uuid'], 'is_active' => ['sometimes', 'boolean'],
        ]);

        return $this->access->limitToBranches(FinancialAccount::query(), $request->user())
            ->openTo($request->user(), FinancialAccount::VIEW, $this->access)
            ->where($filters)->orderBy('code')->paginate(50)
            ->through(fn (FinancialAccount $account) => $this->present($request, $account));
    }

    public function show(Request $request, FinancialAccount $account): array
    {
        return $this->present($request, $account);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->present($request, $this->service->create($request->user(), $request->all())), 201);
    }

    public function update(Request $request, FinancialAccount $account): array
    {
        return $this->present($request, $this->service->update($request->user(), $account, $request->all()));
    }

    public function deactivate(Request $request, FinancialAccount $account): array
    {
        return $this->present($request, $this->service->deactivate($request->user(), $account, $request->all()));
    }

    public function reactivate(Request $request, FinancialAccount $account): array
    {
        return $this->present($request, $this->service->reactivate($request->user(), $account, $request->all()));
    }

    public function events(FinancialAccount $account): Collection
    {
        return $account->events()->get();
    }

    public function assignments(FinancialAccount $account): Collection
    {
        return $account->assignments()->get();
    }

    public function assign(Request $request, FinancialAccount $account): JsonResponse
    {
        return response()->json($this->service->assign($request->user(), $account, $request->all()), 201);
    }

    public function endAssignment(Request $request, AccountAssignment $assignment): AccountAssignment
    {
        return $this->service->endAssignment($request->user(), $assignment);
    }

    public function openingBalance(Request $request, FinancialAccount $account, TransactionService $transactions): JsonResponse
    {
        return response()->json($this->presentTransaction($request, $transactions->recordOpeningBalance($request->user(), $account, $request->all())), 201);
    }

    /** The full account number is for whoever manages the account; balances need their own permission. */
    private function present(Request $request, FinancialAccount $account): array
    {
        $gate = Gate::forUser($request->user());

        return [
            ...$account->toArray(),
            'account_number' => $gate->allows(AccountService::MANAGE, $account) ? $account->account_number : AccountService::masked($account->account_number),
            ...($gate->allows('financial_accounts.view_balances', $account) ? [
                'balance' => $this->amount($account->balance()),
                // Money that may already have moved, although nobody has posted it.
                'drafts' => FinancialTransaction::where('status', TransactionStatus::Draft)->touching(FinancialAccount::whereKey($account->id))->count(),
            ] : []),
        ];
    }

    private function amount(int $hundredths): string
    {
        return ($hundredths < 0 ? '-' : '').Quantity::format(abs($hundredths));
    }
}
