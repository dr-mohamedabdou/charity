<?php

namespace App\Domain\SocialAssessment\Services;

use App\Domain\Beneficiaries\Models\ManagedRecord;
use App\Domain\Identity\Models\User;
use App\Domain\SocialAssessment\AssessmentStatus;
use App\Domain\SocialAssessment\CriterionType;
use App\Domain\SocialAssessment\Models\AssessmentCriterion;
use App\Domain\SocialAssessment\Models\AssessmentValue;
use App\Domain\SocialAssessment\Models\SocialAssessment;
use App\Domain\SocialAssessment\SubjectType;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A draft fixes its criteria, at their versions of that moment, when it is started. Once
 * completed or cancelled it never changes; a mistake is corrected by a new assessment.
 */
class SocialAssessmentService extends SubjectRecordService
{
    private const TEXTS = ['observations', 'results', 'notes'];

    public function create(User $actor, array $attributes): SocialAssessment
    {
        return $this->transaction(function () use ($actor, $attributes) {
            $subject = $this->subjectFrom($actor, 'social_assessments.create', $attributes);
            $data = Validator::make($attributes, [
                'assessment_date' => $this->pastDate(),
                'researcher_user_id' => ['nullable', 'uuid'],
                'corrects_assessment_id' => ['nullable', 'uuid'],
            ])->validate();

            $researcherId = $data['researcher_user_id'] ?? $actor->id;
            $correctsId = $data['corrects_assessment_id'] ?? null;
            $this->ensureResearcher($researcherId, $subject);
            $this->ensure($correctsId === null || SocialAssessment::about($subject)->whereKey($correctsId)->where('status', AssessmentStatus::Completed)->exists(),
                'corrects_assessment_id', 'Only a completed assessment of the same family or beneficiary can be corrected.');

            $assessment = new SocialAssessment;
            $this->saveFor($subject, $assessment, [
                'researcher_user_id' => $researcherId,
                'assessment_date' => $data['assessment_date'] ?? $this->today(),
                'corrects_assessment_id' => $correctsId,
            ]);

            $criteria = AssessmentCriterion::with('currentVersion')->where('is_active', true)
                ->whereIn('applies_to', [SubjectType::of($subject), SubjectType::Both])->get();

            foreach ($criteria as $criterion) {
                (new AssessmentValue)->forceFill([
                    'social_assessment_id' => $assessment->id,
                    'assessment_criterion_id' => $criterion->id,
                    'criterion_version_id' => $criterion->currentVersion->id,
                    'data_type' => $criterion->currentVersion->data_type,
                ])->save();
            }

            $this->record('social_assessment.created', $actor, $assessment, array_filter(['corrects_assessment_id' => $correctsId]));

            return $assessment;
        }, 'corrects_assessment_id', 'This assessment already has a correction.');
    }

    /** Changes a draft. Answers are given as values: {criterion code: answer}, and null clears one. */
    public function update(User $actor, SocialAssessment $assessment, array $attributes): SocialAssessment
    {
        return $this->changeDraft($actor, 'social_assessments.update', $assessment, function (SocialAssessment $draft, ManagedRecord $subject) use ($actor, $attributes) {
            if (array_intersect([...self::TEXTS, 'values'], array_keys($attributes)) !== []) {
                Gate::forUser($actor)->authorize('social_assessments.view_sensitive', $subject);
            }

            $data = Validator::make($attributes, [
                'assessment_date' => ['sometimes', 'required', ...$this->pastDate()],
                'researcher_user_id' => ['sometimes', 'required', 'uuid'],
                ...array_fill_keys(self::TEXTS, ['sometimes', 'nullable', 'string', 'max:10000']),
                'values' => ['sometimes', 'array'],
            ])->validate();

            if (isset($data['researcher_user_id'])) {
                $this->ensureResearcher($data['researcher_user_id'], $subject);
            }

            $answers = $data['values'] ?? [];
            unset($data['values']);
            $this->saveAnswers($draft, $answers);
            $draft->forceFill($data)->save();

            $fields = [...array_intersect(array_keys($data), array_keys($draft->getChanges())), ...($answers === [] ? [] : ['values'])];

            if ($fields !== []) {
                $this->record('social_assessment.updated', $actor, $draft, ['fields' => array_values($fields)]);
            }
        });
    }

    /** Checks that every required criterion is answered, works out the score and closes the assessment. */
    public function complete(User $actor, SocialAssessment $assessment): SocialAssessment
    {
        return $this->changeDraft($actor, 'social_assessments.complete', $assessment, function (SocialAssessment $draft) use ($actor) {
            $values = $draft->values()->with('version', 'criterion')->get();
            $missing = $values->filter(fn (AssessmentValue $value) => $value->version->is_required && $value->answer() === null);

            if ($missing->isNotEmpty()) {
                throw ValidationException::withMessages($missing->mapWithKeys(
                    fn (AssessmentValue $value) => ["values.{$value->criterion->code}" => 'This criterion must be answered.'],
                )->all());
            }

            foreach ($values as $value) {
                $value->forceFill(['points' => $value->version->pointsFor($value->answer())])->save();
            }

            $draft->forceFill([
                'status' => AssessmentStatus::Completed,
                'total_score' => $this->totalScore($draft),
                'completed_at' => now(),
                'completed_by_user_id' => $actor->id,
            ])->save();
            $this->record('social_assessment.completed', $actor, $draft);
        });
    }

    /** Abandons a draft, which stays on record. */
    public function cancel(User $actor, SocialAssessment $assessment): SocialAssessment
    {
        return $this->changeDraft($actor, 'social_assessments.update', $assessment, function (SocialAssessment $draft) use ($actor) {
            $draft->forceFill(['status' => AssessmentStatus::Cancelled])->save();
            $this->record('social_assessment.cancelled', $actor, $draft);
        }, allowArchived: true);
    }

    private function changeDraft(User $actor, string $permission, SocialAssessment $assessment, Closure $change, bool $allowArchived = false): SocialAssessment
    {
        return DB::transaction(function () use ($actor, $permission, $assessment, $change, $allowArchived) {
            $subject = $this->lockSubject($actor, $permission, $assessment->subject(), $allowArchived);
            // PostgreSQL offers only drafts for locking.
            $draft = SocialAssessment::whereKey($assessment->id)->lockForUpdate()->first();
            $this->ensure($draft !== null, 'status', 'Only a draft can be changed. Correct a completed assessment with a new one.');
            $change($draft, $subject);

            return $draft->refresh();
        });
    }

    private function saveAnswers(SocialAssessment $draft, array $answers): void
    {
        $values = $draft->values()->with('version', 'criterion')->get()->keyBy('criterion.code');

        foreach ($answers as $code => $answer) {
            $field = "values.{$code}";
            $value = $values->get($code);
            $this->ensure($value !== null, $field, 'This criterion is not part of the assessment.');

            $check = Validator::make(['answer' => $answer], ['answer' => ['nullable', ...match ($value->data_type) {
                CriterionType::Text => ['string', 'max:5000'],
                CriterionType::Number => ['numeric', 'decimal:0,2', 'between:-999999999999,999999999999'],
                CriterionType::Boolean => ['boolean'],
                CriterionType::Select => ['string', Rule::in($value->version->optionCodes())],
            }]], attributes: ['answer' => $value->version->name]);
            $this->ensure($check->passes(), $field, (string) $check->errors()->first());

            $value->forceFill([$value->data_type->column() => $answer === '' ? null : $answer])->save();
        }
    }

    /** The average of the points, weighted, from 0 to 100; null if nothing is scored. PostgreSQL does exact decimals. */
    private function totalScore(SocialAssessment $assessment): ?string
    {
        return DB::table('assessment_values as v')
            ->join('assessment_criterion_versions as c', fn ($join) => $join
                ->on('c.tenant_id', 'v.tenant_id')->on('c.id', 'v.criterion_version_id'))
            ->where('v.tenant_id', $assessment->tenant_id)->where('v.social_assessment_id', $assessment->id)
            ->whereNotNull('c.weight')
            ->selectRaw('round(sum(v.points * c.weight) / sum(c.weight), 2) as score')
            ->value('score');
    }

    private function ensureResearcher(string $userId, ManagedRecord $subject): void
    {
        $researcher = User::find($userId);

        $this->ensure($researcher !== null && $this->access->hasBranchAccess($researcher, $subject->branch_id), 'researcher_user_id',
            'The researcher must be an active user with access to the branch.');
    }
}
