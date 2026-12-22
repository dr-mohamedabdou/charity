<?php

namespace App\Domain\Assistance\Services;

use App\Domain\Approvals\ApprovalStatus;
use App\Domain\Assistance\Models\Allocation;
use App\Domain\Assistance\Models\ApprovedItem;
use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Assistance\Models\Distribution;
use App\Domain\Assistance\Models\DistributionItem;
use App\Domain\Assistance\Quantity;
use App\Domain\Assistance\RequestStatus;
use App\Domain\Beneficiaries\Models\FamilyMember;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Handovers that really took place. */
class DistributionService extends RequestService
{
    public const METHODS = ['cash', 'bank_transfer', 'e_wallet', 'voucher', 'collection', 'home_delivery', 'other'];

    public const ACKNOWLEDGEMENTS = ['signature', 'fingerprint', 'electronic', 'verbal', 'none'];

    /** Completes the request when everything approved has been delivered. */
    public function deliver(User $actor, AssistanceRequest $request, array $attributes): Distribution
    {
        return $this->transaction(function () use ($actor, $request, $attributes) {
            $request = $this->lockRequest($actor, 'assistance_distributions.record', $request, [RequestStatus::Approved]);
            $data = Validator::make($attributes, [
                'distributed_on' => $this->pastDate(),
                'delivery_method' => ['required', Rule::in(self::METHODS)],
                'payment_reference' => ['nullable', 'string', 'max:100'],
                'recipient_beneficiary_id' => ['nullable', 'required_without:recipient_name', 'prohibits:recipient_name', 'uuid'],
                'recipient_name' => ['nullable', 'string', 'max:255'],
                'recipient_relationship' => ['nullable', 'required_with:recipient_name', 'prohibits:recipient_beneficiary_id', 'string', 'max:100'],
                'acknowledgement' => ['required', Rule::in(self::ACKNOWLEDGEMENTS)],
                'notes' => ['nullable', 'string', 'max:5000'],
                'client_reference' => ['required', 'uuid'],
                'items' => ['required', 'array', 'list', 'max:50'],
                'items.*.allocation_id' => ['required', 'uuid', 'distinct:ignore_case'],
                'items.*.quantity' => ['required', ...Quantity::rules()],
            ])->validate();
            $this->ensureNotRefused($request);

            $items = $data['items'];
            unset($data['items']);
            $data['distributed_on'] ??= $this->today();
            $this->ensure($data['distributed_on'] >= $this->approvedOn($request), 'distributed_on', 'The date must not be before the approval.');
            $this->ensure(! isset($data['recipient_beneficiary_id']) || $this->mayReceive($request, $data['recipient_beneficiary_id']),
                'recipient_beneficiary_id', 'Choose the beneficiary or a current member of the family, or give the name of someone else.');

            $allocations = Allocation::where('assistance_request_id', $request->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($items as $i => $item) {
                $allocation = $allocations->get($item['allocation_id']);
                $this->ensure($allocation !== null, "items.{$i}.allocation_id", 'Choose an allocation of this request.');
                $this->ensure(Quantity::hundredths($item['quantity']) <= $allocation->open(), "items.{$i}.quantity",
                    'Only '.Quantity::format($allocation->open()).' of this allocation is left.');
            }

            $distribution = new Distribution;
            $distribution->forceFill([...$data, 'assistance_request_id' => $request->id, 'recorded_by_user_id' => $actor->id])->save();

            foreach ($items as $item) {
                (new DistributionItem)->forceFill([
                    'distribution_id' => $distribution->id, 'assistance_request_id' => $request->id,
                    'allocation_id' => $item['allocation_id'], 'quantity' => $item['quantity'],
                ])->save();
            }

            if ($this->isFullyDelivered($request)) {
                $this->setStatus($request, RequestStatus::Completed);
            }

            $this->log('recorded', $actor, $request, $distribution);

            return $distribution->refresh()->load('items');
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

            $distribution->forceFill(['reversed_at' => now(), 'reversed_by_user_id' => $actor->id, 'reversal_reason' => $reason])->save();
            $this->setStatus($request, RequestStatus::Approved);
            $this->log('reversed', $actor, $request, $distribution);

            return $distribution->refresh()->load('items');
        }, 'status', 'The request was changed by someone else. Reload and try again.');
    }

    private function approvedOn(AssistanceRequest $request): string
    {
        return $request->approvals()->where('status', ApprovalStatus::Approved)->firstOrFail()->finished_at
            ->setTimezone($this->context->current()->timezone)->toDateString();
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
