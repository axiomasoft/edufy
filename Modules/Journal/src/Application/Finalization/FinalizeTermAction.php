<?php

declare(strict_types=1);

namespace Journal\Application\Finalization;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Journal\Application\Marks\JournalEvents;
use Journal\Application\Marks\MarkValueValidator;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkData;
use Journal\Contracts\TermMarkCalculation;
use Journal\Contracts\TermMarkFinalizer;
use Journal\Domain\Calculation\TermMarkCalculator;
use Journal\Domain\Events\MarkCorrected;
use Journal\Domain\Events\TermFinalized;
use Journal\Domain\Models\GradeCategory;
use Journal\Domain\Models\GradeScale;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Domain\Queries\ActiveTeachingsQuery;
use Journal\Domain\Queries\EffectiveMarkQuery;
use Journal\Policies\JournalPolicy;
use Platform\Contracts\SettingsPort;

final readonly class FinalizeTermAction implements TermMarkFinalizer
{
    public function __construct(
        private ActiveTeachingsQuery $teachings,
        private EffectiveMarkQuery $effective,
        private TermMarkCalculator $calculator,
        private JournalPolicy $policy,
        private SettingsPort $settings,
        private JournalEvents $events,
        private MarkValueValidator $values,
    ) {}

    public function preview(string $studentId, string $termId, string $actorId): array
    {
        $result = [];
        foreach ($this->teachings->ids(studentId: $studentId, termId: $termId) as $subjectId) {
            $subject = $this->policy->write(actorId: $actorId, subjectId: $subjectId);
            $result[$subjectId] = $this->calculation(studentId: $studentId, termId: $termId, subjectId: $subjectId, scaleId: $subject->scaleId, schoolId: $subject->schoolId);
        }

        return $result;
    }

    public function finalize(string $studentId, string $termId, string $actorId, bool $confirmed = false): array
    {
        return DB::transaction(callback: function () use ($studentId, $termId, $actorId, $confirmed): array {
            $result = [];
            foreach ($this->teachings->ids(studentId: $studentId, termId: $termId) as $subjectId) {
                $subject = $this->policy->write(actorId: $actorId, subjectId: $subjectId);
                $mode = $this->settings->resolve(key: 'jrn.term_mark_finalization_mode', scopeIds: ['school' => $subject->schoolId]);
                if ($mode === 'teacher_confirm' && ! $confirmed) {
                    throw new JournalException('Расчёт должен быть явно подтверждён преподавателем.');
                }
                $existing = Mark::query()
                    ->where(column: 'student_id', operator: '=', value: $studentId)
                    ->where(column: 'class_subject_id', operator: '=', value: $subjectId)
                    ->where(column: 'term_id', operator: '=', value: $termId)
                    ->where(column: 'mark_kind', operator: '=', value: 'term')
                    ->whereNull('corrects_mark_id')
                    ->lockForUpdate()
                    ->exists();
                if ($existing) {
                    throw new JournalException('Итог уже финализирован: изменение возможно только коррекцией.');
                }
                $calculation = $this->calculation(studentId: $studentId, termId: $termId, subjectId: $subjectId, scaleId: $subject->scaleId, schoolId: $subject->schoolId);
                if ($calculation->requiresManualInput) {
                    throw new JournalException($calculation->reason ?? 'Требуется ручной ввод.');
                }
                $mark = Mark::query()->create(attributes: [
                    'school_id' => $subject->schoolId,
                    'student_id' => $studentId,
                    'class_subject_id' => $subjectId,
                    'class_session_id' => null,
                    'assignment_id' => null,
                    'submission_id' => null,
                    'term_id' => $termId,
                    'mark_kind' => 'term',
                    'value' => $calculation->value,
                    'numeric_value' => $calculation->numericValue,
                    'scale_id' => $subject->scaleId,
                    'category_id' => null,
                    'weight' => 1,
                    'comment' => null,
                    'graded_by' => $actorId,
                    'source' => 'manual',
                    'ai_task_id' => null,
                    'corrects_mark_id' => null,
                ]);
                $this->events->publish(class: TermFinalized::class, payload: ['mark_id' => $mark->id, 'student_id' => $studentId, 'term_id' => $termId], actorId: $actorId);
                $result[$subjectId] = new MarkData(id: $mark->id, rootId: $mark->id, studentId: $studentId, value: $mark->value, correctsMarkId: null);
            }

            return $result;
        });
    }

    public function correct(string $markId, string $value, string $actorId): MarkData
    {
        return DB::transaction(callback: function () use ($markId, $value, $actorId): MarkData {
            $mark = Mark::query()->whereKey($markId)->lockForUpdate()->firstOrFail();
            if (! in_array($mark->mark_kind->value, ['term', 'year', 'exam'], true)) {
                throw new JournalException('Этим сценарием исправляются только итоговые оценки.');
            }
            if (Mark::query()->where(column: 'corrects_mark_id', operator: '=', value: $markId)->exists()) {
                throw new JournalException('Оценка уже исправлена. Обновите текущую версию.');
            }
            $this->policy->write(actorId: $actorId, subjectId: $mark->class_subject_id);
            $attributes = $mark->getAttributes();
            unset($attributes['id'], $attributes['created_at'], $attributes['updated_at']);
            $attributes['value'] = $value;
            $attributes['numeric_value'] = $value === 'н/а' ? null : $this->values->numericValue(scaleId: $mark->scale_id, value: $value);
            $attributes['graded_by'] = $actorId;
            $attributes['corrects_mark_id'] = $markId;
            $corrected = Mark::query()->create(attributes: $attributes);
            $root = $this->effective->roots(markIds: [$markId])[$markId];
            $this->events->publish(class: MarkCorrected::class, payload: ['mark_id' => $corrected->id, 'corrects_mark_id' => $markId, 'student_id' => $mark->student_id], actorId: $actorId);

            return new MarkData(id: $corrected->id, rootId: $root, studentId: $mark->student_id, value: $corrected->value, correctsMarkId: $markId);
        });
    }

    private function calculation(string $studentId, string $termId, string $subjectId, ?string $scaleId, string $schoolId): TermMarkCalculation
    {
        if ($scaleId === null) {
            return TermMarkCalculation::blocked('Для предмета не задана шкала: требуется ручной ввод.');
        }

        $roots = Mark::query()
            ->where(column: 'student_id', operator: '=', value: $studentId)
            ->where(column: 'class_subject_id', operator: '=', value: $subjectId)
            ->where(column: 'term_id', operator: '=', value: $termId)
            ->whereIn('mark_kind', ['current', 'homework', 'test', 'quiz'])
            ->whereNull('corrects_mark_id')
            ->pluck('id')
            ->all();
        $leafIds = array_map(fn (MarkData $mark): string => $mark->id, $this->effective->effective(rootIds: $roots));
        $marks = Mark::query()->whereIn('id', $leafIds)->get();
        $categories = GradeCategory::query()->whereIn('id', $marks->pluck('category_id')->filter()->all())->get()->keyBy('id');
        $input = $this->applyRetakeRule(
            marks: $marks->all(),
            categories: $categories->all(),
            rule: $this->settings->resolve(key: 'jrn.retake_counting_rule', scopeIds: ['school' => $schoolId, 'class_subject' => $subjectId]),
        );
        $scale = GradeScale::query()->findOrFail($scaleId);

        return $this->calculator->term(
            scale: $scale,
            marks: $input,
            weighting: $this->settings->resolve(key: 'jrn.term_calculation_weighting', scopeIds: ['school' => $schoolId]),
            rounding: $this->settings->resolve(key: 'jrn.grade_rounding_mode', scopeIds: ['school' => $schoolId]),
            passFailRule: $this->settings->resolve(key: 'jrn.pass_fail_term_rule', scopeIds: ['school' => $schoolId]),
        );
    }

    /**
     * @param  list<Mark>  $marks
     * @param  array<string, GradeCategory>  $categories
     * @return list<array{value: string, numeric_value: string|null, weight: string|int|float, category_weight: string|int|float|null}>
     */
    private function applyRetakeRule(array $marks, array $categories, string $rule): array
    {
        $submissions = Submission::query()->whereIn('id', array_values(array_filter(array_map(fn (Mark $mark): ?string => $mark->submission_id, $marks))))->get()->keyBy('id');
        $groups = [];
        foreach ($marks as $mark) {
            $submission = $mark->submission_id === null ? null : $submissions->get($mark->submission_id);
            $groups[$submission === null ? "mark:{$mark->id}" : "assignment:{$submission->assignment_id}"][] = [$mark, $submission?->attempt ?? 0];
        }

        $result = [];
        foreach ($groups as $group) {
            usort($group, fn (array $a, array $b): int => $b[1] <=> $a[1]);
            [$selected] = $group[0];
            if ($rule === 'best_attempt') {
                $numeric = array_filter($group, fn (array $entry): bool => $entry[0]->numeric_value !== null);
                if ($numeric !== []) {
                    usort($numeric, fn (array $a, array $b): int => (float) $b[0]->numeric_value <=> (float) $a[0]->numeric_value);
                    [$selected] = $numeric[0];
                }
            }
            $numericValue = $selected->numeric_value;
            if ($rule === 'average_attempts' && count($group) > 1) {
                $numeric = array_map(fn (array $entry): ?string => $entry[0]->numeric_value, $group);
                if (! in_array(null, $numeric, true)) {
                    $numericValue = number_format(array_sum(array_map('floatval', $numeric)) / count($numeric), 2, '.', '');
                }
            } elseif ($rule !== 'latest_attempt' && $rule !== 'best_attempt') {
                throw new InvalidArgumentException('Неизвестное правило пересдачи.');
            }
            $result[] = [
                'value' => $selected->value,
                'numeric_value' => $numericValue,
                'weight' => $selected->weight,
                'category_weight' => $selected->category_id === null ? null : ($categories[$selected->category_id]->weight ?? null),
            ];
        }

        return $result;
    }
}
