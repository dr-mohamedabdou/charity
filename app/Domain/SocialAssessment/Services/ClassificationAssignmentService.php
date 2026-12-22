<?php

namespace App\Domain\SocialAssessment\Services;

use App\Domain\Identity\Models\User;
use App\Domain\SocialAssessment\Models\BeneficiaryClassification;
use App\Domain\SocialAssessment\Models\ClassificationAssignment;
use Illuminate\Support\Facades\Validator;

class ClassificationAssignmentService extends SubjectRecordService
{
    /** Assigns a classification, ending the current one in the same category on the same date. */
    public function assign(User $actor, array $attributes): ClassificationAssignment
    {
        return $this->transaction(function () use ($actor, $attributes) {
            $subject = $this->subjectFrom($actor, 'classifications.assign', $attributes);
            $data = Validator::make($attributes, [
                'classification_id' => ['required', 'uuid'],
                'reason' => ['required', 'string', 'max:5000'],
                'effective_from' => $this->pastDate(),
            ])->validate();

            $classification = BeneficiaryClassification::whereKey($data['classification_id'])->sharedLock()->first();
            $this->ensure($classification?->is_active === true, 'classification_id', 'Choose an active classification.');

            $history = fn () => ClassificationAssignment::about($subject)->where('category', $classification->category);
            $current = $history()->whereNull('effective_to')->first();
            $from = $data['effective_from'] ?? $this->today();

            $this->ensure($current?->classification_id !== $classification->id, 'classification_id', 'This classification is already current.');
            $this->ensure($from >= (string) max($current?->effective_from->toDateString(), $history()->max('effective_to')), 'effective_from',
                'The date must not be before the previous classification in this category.');

            $current?->forceFill(['effective_to' => $from, 'ended_by_user_id' => $actor->id])->save();

            $assignment = new ClassificationAssignment;
            $this->saveFor($subject, $assignment, [
                'classification_id' => $classification->id,
                'category' => $classification->category,
                'classification_name' => $classification->name,
                'reason' => $data['reason'],
                'effective_from' => $from,
                'assigned_by_user_id' => $actor->id,
            ]);
            $this->record('classification_assignment.started', $actor, $assignment, [
                'classification_id' => $classification->id, 'replaced_assignment_id' => $current?->id,
            ]);

            return $assignment;
        }, 'classification_id', 'The classification was changed by someone else. Reload and try again.');
    }

    /** Ends a classification without giving another. */
    public function end(User $actor, ClassificationAssignment $assignment, array $attributes = []): ClassificationAssignment
    {
        return $this->transaction(function () use ($actor, $assignment, $attributes) {
            $this->lockSubject($actor, 'classifications.assign', $assignment->subject(), allowArchived: true);
            $current = ClassificationAssignment::whereKey($assignment->id)->whereNull('effective_to')->first();
            $this->ensure($current !== null, 'effective_to', 'This classification has already ended.');

            $data = Validator::make($attributes, [
                'effective_to' => $this->pastDate(),
                'end_reason' => ['required', 'string', 'max:5000'],
            ])->validate();
            $to = $data['effective_to'] ?? $this->today();
            $this->ensure($to >= $current->effective_from->toDateString(), 'effective_to', 'The date must not be before the classification started.');

            $current->forceFill(['effective_to' => $to, 'end_reason' => $data['end_reason'], 'ended_by_user_id' => $actor->id])->save();
            $this->record('classification_assignment.ended', $actor, $current);

            return $current;
        }, 'classification_id', 'The classification was changed by someone else. Reload and try again.');
    }
}
