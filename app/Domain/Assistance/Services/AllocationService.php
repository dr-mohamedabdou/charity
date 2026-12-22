<?php

namespace App\Domain\Assistance\Services;

use App\Domain\Assistance\Models\Allocation;
use App\Domain\Assistance\Models\AllocationRelease;
use App\Domain\Assistance\Models\ApprovedItem;
use App\Domain\Assistance\Models\AssistanceRequest;
use App\Domain\Assistance\Models\RequestClosure;
use App\Domain\Assistance\Quantity;
use App\Domain\Assistance\RequestStatus;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\Validator;

/** Setting approved assistance aside for delivery. This is a plan: nothing has been handed over. */
class AllocationService extends RequestService
{
    private const PERMISSION = 'assistance_allocations.manage';

    public function allocate(User $actor, AssistanceRequest $request, array $attributes): Allocation
    {
        return $this->transaction(function () use ($actor, $request, $attributes) {
            $request = $this->lockRequest($actor, self::PERMISSION, $request, [RequestStatus::Approved]);
            $data = Validator::make($attributes, [
                'approved_item_id' => ['required', 'uuid'],
                'quantity' => ['required', ...Quantity::rules()],
                'planned_on' => ['nullable', 'date_format:Y-m-d', "after_or_equal:{$this->today()}", 'before:2200-01-01'],
                'funding_note' => ['nullable', 'string', 'max:500'],
                'client_reference' => ['required', 'uuid'],
            ])->validate();
            $this->ensureNotRefused($request);

            $item = ApprovedItem::where('assistance_request_id', $request->id)->whereKey($data['approved_item_id'])->first();
            $this->ensure($item !== null, 'approved_item_id', 'Choose an approved item of this request.');
            $left = Quantity::hundredths($item->approved_quantity) - Quantity::hundredths($item->allocated_quantity);
            $this->ensure(Quantity::hundredths($data['quantity']) <= $left, 'quantity', 'Only '.Quantity::format($left).' is left to allocate.');

            $allocation = new Allocation;
            $allocation->forceFill([...$data, 'assistance_request_id' => $request->id, 'allocated_by_user_id' => $actor->id])->save();
            $this->record('assistance_allocation.created', $actor, $request, ['entity_id' => $allocation->id, 'assistance_request_id' => $request->id]);

            return $allocation->refresh();
        }, 'client_reference', 'This allocation has already been saved.');
    }

    /** Gives back whatever has not been delivered, so that it can be allocated again. */
    public function release(User $actor, Allocation $allocation, array $attributes): Allocation
    {
        return $this->transaction(function () use ($actor, $allocation, $attributes) {
            $request = $this->lockRequest($actor, self::PERMISSION, $allocation->request, [RequestStatus::Approved], allowArchived: true);
            $allocation = Allocation::whereKey($allocation->id)->lockForUpdate()->firstOrFail();
            $this->ensure($allocation->open() > 0, 'quantity', 'Nothing is left to release.');
            $this->giveBack($actor, $request, $allocation, $this->reason($attributes));

            return $allocation->refresh();
        }, 'status', 'The request was changed by someone else. Reload and try again.');
    }

    /** Ends an approved request although not everything has been delivered. */
    public function close(User $actor, AssistanceRequest $request, array $attributes): AssistanceRequest
    {
        return $this->transaction(function () use ($actor, $request, $attributes) {
            $request = $this->lockRequest($actor, self::PERMISSION, $request, [RequestStatus::Approved], allowArchived: true);
            $reason = $this->reason($attributes);

            foreach (Allocation::where('assistance_request_id', $request->id)->orderBy('id')->lockForUpdate()->get() as $allocation) {
                if ($allocation->open() > 0) {
                    $this->giveBack($actor, $request, $allocation, $reason);
                }
            }

            (new RequestClosure)->forceFill(['assistance_request_id' => $request->id, 'reason' => $reason, 'closed_by_user_id' => $actor->id])->save();
            $this->setStatus($request, RequestStatus::Closed);
            $this->record('assistance_request.closed', $actor, $request);

            return $request;
        }, 'status', 'The request was changed by someone else. Reload and try again.');
    }

    private function giveBack(User $actor, AssistanceRequest $request, Allocation $allocation, string $reason): void
    {
        // PostgreSQL adds it to the allocation's total.
        (new AllocationRelease)->forceFill([
            'assistance_request_id' => $request->id, 'allocation_id' => $allocation->id,
            'quantity' => Quantity::format($allocation->open()), 'reason' => $reason, 'released_by_user_id' => $actor->id,
        ])->save();
        $this->record('assistance_allocation.released', $actor, $request, ['entity_id' => $allocation->id, 'assistance_request_id' => $request->id]);
    }

    private function reason(array $attributes): string
    {
        return Validator::make($attributes, ['reason' => ['required', 'string', 'max:5000']])->validate()['reason'];
    }
}
