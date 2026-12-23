<?php

namespace App\Domain\Assistance\Services;

use App\Domain\Approvals\ApprovalStatus;
use App\Domain\Assistance\Models\Allocation;
use App\Domain\Assistance\Models\ApprovedItem;
use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Assistance\Models\AssistanceRequestItem;
use App\Domain\Assistance\Models\Distribution;
use App\Domain\Assistance\Models\DistributionItem;
use App\Domain\Assistance\Quantity;
use App\Domain\Assistance\RequestStatus;
use App\Domain\Beneficiaries\Models\FamilyMember;
use App\Domain\Finance\Models\FinancialSetup;
use App\Domain\Finance\Services\AssistancePaymentService;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessControl;
use App\Domain\Identity\Services\SecurityLog;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Handovers that really took place. */
class DistributionService extends RequestService
{
    /** By what is delivered. One delivery is of money or in kind, never both. */
    public const METHODS = [
        AssistanceRequestItem::MONEY => ['cash', 'bank_transfer', 'e_wallet', 'cheque', 'voucher', 'other'],
        AssistanceRequestItem::IN_KIND => ['voucher', 'collection', 'home_delivery', 'other'],
    ];

    public const ACKNOWLEDGEMENTS = ['signature', 'fingerprint', 'electronic', 'verbal', 'none'];

    public function __construct(AccessControl $access, TenantContext $context, SecurityLog $log, private readonly AssistancePaymentService $payments)
    {
        parent::__construct($access, $context, $log);
    }

    /**
     * Completes the request when everything approved has been delivered. Once finance is set up, money is paid
     * from an account at the same time, except for what is recorded again from before then.
     */
    public function deliver(User $actor, AssistanceRequest $request, array $attributes): Distribution
    {
        return $this->transaction(function () use ($actor, $request, $attributes) {
            $request = $this->lockRequest($actor, 'assistance_distributions.record', $request, [RequestStatus::Approved]);
            $this->ensureNotFinalApprover($actor, $request);
            $data = Validator::make($attributes, [
                'distributed_on' => $this->pastDate(),
                'delivery_method' => ['required', Rule::in(array_merge(...array_values(self::METHODS)))],
                // The number, for a cheque.
                'payment_reference' => ['nullable', 'required_if:delivery_method,cheque', 'string', 'max:100'],
                'recipient_beneficiary_id' => ['nullable', 'required_without:recipient_name', 'prohibits:recipient_name', 'uuid'],
                'recipient_name' => ['nullable', 'string', 'max:255'],
                'recipient_relationship' => ['nullable', 'required_with:recipient_name', 'prohibits:recipient_beneficiary_id', 'string', 'max:100'],
                'acknowledgement' => ['required', Rule::in(self::ACKNOWLEDGEMENTS)],
                'notes' => ['nullable', 'string', 'max:5000'],
                'account_id' => ['nullable', 'uuid'],
                'replaces_distribution_id' => ['nullable', 'uuid'],
                'client_reference' => ['required', 'uuid'],
                'items' => ['required', 'array', 'list', 'max:50'],
                'items.*.allocation_id' => ['required', 'uuid', 'distinct:ignore_case'],
                'items.*.quantity' => ['required', ...Quantity::rules()],
            ])->validate();
            $this->ensureNotRefused($request);

            $items = $data['items'];
            $accountId = $data['account_id'] ?? null;
            unset($data['items'], $data['account_id']);
            $data['distributed_on'] ??= $this->today();
            $this->ensure(! isset($data['recipient_beneficiary_id']) || $this->mayReceive($request, $data['recipient_beneficiary_id']),
                'recipient_beneficiary_id', 'Choose the beneficiary or a current member of the family, or give the name of someone else.');

            $allocations = Allocation::where('assistance_request_id', $request->id)->orderBy('id')->lockForUpdate()->with('approvedItem.item')->get()->keyBy('id');
            $kinds = [];

            foreach ($items as $i => $item) {
                $allocation = $allocations->get($item['allocation_id']);
                $this->ensure($allocation !== null, "items.{$i}.allocation_id", 'Choose an allocation of this request.');
                $this->ensure(Quantity::hundredths($item['quantity']) <= $allocation->open(), "items.{$i}.quantity",
                    'Only '.Quantity::format($allocation->open()).' of this allocation is left.');
                $this->ensure($data['distributed_on'] >= $allocation->created_at->setTimezone($this->context->current()->timezone)->toDateString(),
                    'distributed_on', 'The date must not be before the allocation.');
                $kinds[] = $allocation->approvedItem->item->kind;
            }

            $this->ensure(count(array_unique($kinds)) === 1, 'items', 'Record money and goods as separate deliveries.');
            $this->ensure(in_array($data['delivery_method'], self::METHODS[$kinds[0]], true), 'delivery_method', 'This method does not suit what is delivered.');

            $setup = $kinds[0] === AssistanceRequestItem::MONEY ? $this->payments->setup() : null;
            $replaced = isset($data['replaces_distribution_id']) ? $this->lockReplaced($request, $setup, $data, $items) : null;
            $isPaid = $setup !== null && $replaced === null && AssistancePaymentService::isPaidAtHandover($kinds[0], $data['delivery_method']);
            $this->ensure($isPaid || $accountId === null, 'account_id', 'Nothing is paid from an account for this delivery.');
            $this->ensure(! $isPaid || $accountId !== null, 'account_id', 'Choose the account that pays.');
            $account = $isPaid ? $this->payments->payer($actor, $accountId, $data['delivery_method']) : null;

            if ($setup !== null && $data['delivery_method'] === 'voucher') {
                $this->payments->authorizeVoucher($actor, $request->subject());
            }

            if ($setup !== null && $replaced === null) {
                $this->payments->ensureOpen($data['distributed_on']);
            }

            $returned = $replaced === null ? null : $this->payments->lockIncomeToCorrect($actor, $replaced);

            $distribution = new Distribution;
            $distribution->forceFill([...$data, 'kind' => $kinds[0], 'assistance_request_id' => $request->id, 'recorded_by_user_id' => $actor->id])->save();

            foreach ($items as $item) {
                (new DistributionItem)->forceFill([
                    'distribution_id' => $distribution->id, 'assistance_request_id' => $request->id,
                    'allocation_id' => $item['allocation_id'], 'quantity' => $item['quantity'],
                ])->save();
            }

            if ($account !== null) {
                // PostgreSQL has filled in the branch.
                $this->payments->pay($actor, $setup, $distribution->refresh(), $account);
            }

            if ($returned !== null) {
                $this->payments->correctIncome($actor, $replaced, $returned);
            }

            if ($this->isFullyDelivered($request)) {
                $this->setStatus($request, RequestStatus::Completed);
            }

            $this->log('recorded', $actor, $request, $distribution);

            return $distribution->refresh()->load('items', 'payment');
        }, 'client_reference', 'This delivery has already been saved.');
    }

    /** For a delivery recorded wrongly. The request opens again, so that the right one can be recorded. */
    public function reverse(User $actor, Distribution $distribution, array $attributes): Distribution
    {
        return $this->transaction(function () use ($actor, $distribution, $attributes) {
            $request = $this->lockRequest($actor, 'assistance_distributions.reverse', $distribution->request,
                [RequestStatus::Approved, RequestStatus::Completed, RequestStatus::Closed], allowArchived: true);
            $reason = Validator::make($attributes, ['reason' => ['required', 'string', 'max:5000']])->validate()['reason'];
            $distribution = Distribution::whereKey($distribution->id)->whereNull('reversed_at')->lockForUpdate()->first();
            $this->ensure($distribution !== null, 'reversed_at', 'This delivery has already been reversed.');

            $setup = $distribution->kind === AssistanceRequestItem::MONEY ? $this->payments->setup() : null;
            $input = ['kind' => null];
            $accounts = [];

            if ($setup !== null) {
                if ($distribution->recorded_by_user_id === $actor->id) {
                    throw new AuthorizationException('Someone else must reverse a delivery of money.');
                }

                $input = $this->payments->reversalInput($setup, $distribution, $attributes);
                $accounts = $this->payments->accountsToUndo($actor, $distribution, $input);
            }

            $distribution->forceFill(['reversed_at' => now(), 'reversed_by_user_id' => $actor->id, 'reversal_reason' => $reason,
                'reversal_kind' => $input['kind'], 'returned_on' => $input['returned_on'] ?? null])->save();

            foreach ($accounts as $account) {
                $this->payments->undo($actor, $setup, $distribution, $account, $input);
            }

            $this->setStatus($request, RequestStatus::Approved);
            $this->log('reversed', $actor, $request, $distribution);

            return $distribution->refresh()->load('items');
        }, 'status', 'The request was changed by someone else. Reload and try again.');
    }

    /**
     * The reversed delivery, made before the start of finance, that is recorded again. Nothing is paid for it,
     * so it is dated before the start as well, and is never larger than what was recorded at first.
     */
    private function lockReplaced(AssistanceRequest $request, ?FinancialSetup $setup, array $data, array $items): Distribution
    {
        $this->ensure($setup !== null, 'replaces_distribution_id', 'Finance has not been started. Record the delivery as usual.');
        $start = $setup->starts_on->toDateString();
        $replaced = Distribution::whereKey($data['replaces_distribution_id'])->where('assistance_request_id', $request->id)->where('kind', AssistanceRequestItem::MONEY)
            ->whereNotNull('reversed_at')->where('distributed_on', '<', $start)->first();
        $this->ensure($replaced !== null, 'replaces_distribution_id', 'Choose a reversed delivery of money of this request that was made before finance was started.');
        $this->ensure(Distribution::where('replaces_distribution_id', $replaced->id)->doesntExist(), 'replaces_distribution_id', 'This delivery has already been recorded again.');
        $this->ensure($data['distributed_on'] < $start, 'distributed_on', "The date must be before {$start}, when finance was started.");
        $first = $replaced;

        while ($first->replaces_distribution_id !== null) {
            $first = Distribution::findOrFail($first->replaces_distribution_id);
        }

        $total = fn (iterable $quantities) => collect($quantities)->sum(Quantity::hundredths(...));
        $this->ensure($total(array_column($items, 'quantity')) <= $total($first->items->pluck('quantity')), 'items', 'This is more than was recorded at first.');

        return $replaced;
    }

    /** Approving and handing over need two people. */
    private function ensureNotFinalApprover(User $actor, AssistanceRequest $request): void
    {
        $final = $request->approvals()->where('status', ApprovalStatus::Approved)->firstOrFail()
            ->actions()->with('step')->get()->sortBy('step.step_order')->last();

        if ($final->actor_user_id === $actor->id) {
            throw new AuthorizationException('Whoever gave the final approval cannot record the delivery.');
        }
    }

    /** The beneficiary, or anyone who is now in the same family. */
    private function mayReceive(AssistanceRequest $request, string $beneficiaryId): bool
    {
        if ($request->beneficiary_id === $beneficiaryId) {
            return true;
        }

        $familyId = $request->family_id
            ?? FamilyMember::where('beneficiary_id', $request->beneficiary_id)->whereNull('ended_at')->value('family_id');

        return $familyId !== null && FamilyMember::where('family_id', $familyId)->where('beneficiary_id', $beneficiaryId)->whereNull('ended_at')->exists();
    }

    private function isFullyDelivered(AssistanceRequest $request): bool
    {
        $approved = ApprovedItem::where('assistance_request_id', $request->id)->sum('approved_quantity');
        $delivered = Allocation::where('assistance_request_id', $request->id)->sum('delivered_quantity');

        // No item can exceed what was approved for it, so equal sums mean every item is complete.
        return Quantity::hundredths($approved) === Quantity::hundredths($delivered);
    }

    private function log(string $event, User $actor, AssistanceRequest $request, Distribution $distribution): void
    {
        $this->record("assistance_distribution.{$event}", $actor, $request, [
            'entity_id' => $distribution->id, 'assistance_request_id' => $request->id, 'after' => ['status' => $request->status->value],
        ]);
    }
}
