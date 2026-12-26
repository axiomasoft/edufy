<?php

declare(strict_types=1);

namespace Journal\Application\Finalization;

use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Journal\Application\Marks\JournalEvents;
use Journal\Application\Marks\MarkValueValidator;
use Journal\Application\Policies\JournalPolicy;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\FinalMarkInput;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkData;
use Journal\Contracts\TermMarkCalculation;
use Journal\Contracts\TermMarkFinalizer;
use Journal\Domain\Calculation\TermMarkCalculator;
use Journal\Domain\Events\FinalMarkFinalized;
use Journal\Domain\Events\MarkCorrected;
use Journal\Domain\Events\TermFinalized;
use Journal\Domain\Models\FinalizedStatement;
use Journal\Domain\Models\FinalizedStatementEntry;
use Journal\Domain\Models\GradeCategory;
use Journal\Domain\Models\GradeScale;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Domain\Queries\ActiveTeachingsQuery;
use Journal\Domain\Queries\EffectiveMarkQuery;
use SchoolOrg\Contracts\JournalSubjectReader;

final readonly class FinalizeTerm implements TermMarkFinalizer
{
    public function __construct(
        private ActiveTeachingsQuery $teachings,
        private EffectiveMarkQuery $effective,
        private TermMarkCalculator $calculator,
        private JournalPolicy $policy,
        private SettingsPort $settings,
        private JournalEvents $events,
        private MarkValueValidator $values,
        private JournalSubjectReader $subjects,
        private StatementArchive $archive,
    ) {}

    /**
     * @param  non-empty-list<string>  $classSubjectIds
     * @return array<string, TermMarkCalculation>
     */
    public function preview(string $studentId, string $termId, array $classSubjectIds, string $actorId): array
    {
        $result = [];
        foreach ($this->authorizedSubjectIds(studentId: $studentId, termId: $termId, classSubjectIds: $classSubjectIds, actorId: $actorId) as $subjectId) {
            $subject = $this->policy->write(actorId: $actorId, subjectId: $subjectId);
            $result[$subjectId] = $this->calculation(studentId: $studentId, termId: $termId, subjectId: $subjectId, scaleId: $subject->scaleId, schoolId: $subject->schoolId);
        }

        return $result;
    }

    /**
     * @param  non-empty-list<string>  $classSubjectIds
     * @return array<string, MarkData>
     */
    public function finalize(string $studentId, string $termId, array $classSubjectIds, string $actorId, bool $confirmed = false): array
    {
        $composition = array_map(fn (string $subjectId): array => ['student_id' => $studentId, 'class_subject_id' => $subjectId], $classSubjectIds);
        $statement = $this->finalizeStatement(composition: $composition, termId: $termId, actorId: $actorId, idempotencyKey: (string) Str::uuid7(), confirmed: $confirmed);
        $result = [];
        foreach (FinalizedStatementEntry::query()->where('statement_id', $statement->id)->get() as $entry) {
            $result[$entry->class_subject_id] = new MarkData(id: $entry->captured_mark_id, rootId: $entry->captured_mark_id, studentId: $entry->student_id, value: $entry->value, correctsMarkId: null);
        }

        return $result;
    }

    /** @param non-empty-list<array{student_id:string,class_subject_id:string}> $composition */
    public function finalizeStatement(array $composition, string $termId, string $actorId, string $idempotencyKey, bool $confirmed = false, ?string $signatureRef = null): FinalizedStatement
    {
        if (! $confirmed) {
            throw new JournalException('Statement requires explicit human confirmation.');
        }

        return $this->archive->finalize(composition: $composition, periodId: $termId, kind: 'term', actorId: $actorId, key: $idempotencyKey, signatureRef: $signatureRef, finalize: function () use ($composition, $termId, $actorId): array {
            $markIds = [];
            foreach ($composition as $row) {
                $result = $this->finalizeTermRows(studentId: $row['student_id'], termId: $termId, classSubjectIds: [$row['class_subject_id']], actorId: $actorId, confirmed: true);
                $markIds[] = $result[$row['class_subject_id']]->id;
            }

            return $this->marksInOrder($markIds);
        });
    }

    /** @param non-empty-list<string> $classSubjectIds
     * @return array<string, MarkData>
     */
    private function finalizeTermRows(string $studentId, string $termId, array $classSubjectIds, string $actorId, bool $confirmed = false): array
    {
        return DB::transaction(callback: function () use ($studentId, $termId, $classSubjectIds, $actorId, $confirmed): array {
            $result = [];
            foreach ($this->authorizedSubjectIds(studentId: $studentId, termId: $termId, classSubjectIds: $classSubjectIds, actorId: $actorId) as $subjectId) {
                $subject = $this->policy->write(actorId: $actorId, subjectId: $subjectId);
                $mode = $this->settingString(key: 'jrn.term_mark_finalization_mode', schoolId: $subject->schoolId);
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

    public function finalizeFinal(FinalMarkInput $input): MarkData
    {
        if (! $input->confirmed) {
            throw new JournalException('Statement requires explicit human confirmation.');
        }
        $statement = $this->archive->finalize(
            composition: [['student_id' => $input->studentId, 'class_subject_id' => $input->classSubjectId]],
            periodId: $input->academicYearId, kind: $input->kind, actorId: $input->actorId,
            key: (string) Str::uuid7(),
            finalize: function () use ($input): array {
                return [Mark::query()->findOrFail($this->finalizeFinalRow($input)->id)];
            },
        );
        $entry = FinalizedStatementEntry::query()->where('statement_id', $statement->id)->firstOrFail();

        return new MarkData(id: $entry->captured_mark_id, rootId: $entry->captured_mark_id, studentId: $entry->student_id, value: $entry->value, correctsMarkId: null);
    }

    private function finalizeFinalRow(FinalMarkInput $input): MarkData
    {
        if (! in_array($input->kind, ['year', 'exam'], true)) {
            throw new JournalException('Итоговая оценка может быть только годовой или экзаменационной.');
        }

        return DB::transaction(callback: function () use ($input): MarkData {
            $subject = $this->policy->write(actorId: $input->actorId, subjectId: $input->classSubjectId);
            if ($subject->academicYearId !== $input->academicYearId) {
                throw new JournalException('Учебный год не соответствует преподаванию.');
            }
            $available = array_flip($this->teachings->idsForYear(studentId: $input->studentId, academicYearId: $input->academicYearId));
            if (! isset($available[$input->classSubjectId])) {
                throw new JournalException('Ученик не участвовал в преподавании в оцениваемом учебном году.');
            }
            $mode = $this->settingString(key: 'jrn.term_mark_finalization_mode', schoolId: $subject->schoolId);
            if ($mode === 'teacher_confirm' && ! $input->confirmed) {
                throw new JournalException('Расчёт должен быть явно подтверждён преподавателем.');
            }
            $existing = Mark::query()
                ->where(column: 'student_id', operator: '=', value: $input->studentId)
                ->where(column: 'class_subject_id', operator: '=', value: $input->classSubjectId)
                ->where(column: 'academic_year_id', operator: '=', value: $input->academicYearId)
                ->where(column: 'mark_kind', operator: '=', value: $input->kind)
                ->whereNull('corrects_mark_id')
                ->lockForUpdate()
                ->exists();
            if ($existing) {
                throw new JournalException('Итог уже финализирован: изменение возможно только коррекцией.');
            }

            $scale = GradeScale::query()->findOrFail($subject->scaleId);
            $calculation = $this->finalCalculation(input: $input, scale: $scale, schoolId: $subject->schoolId);
            if ($calculation->requiresManualInput && $input->manualValue === null) {
                throw new JournalException($calculation->reason ?? 'Требуется ручной ввод.');
            }
            $value = $input->manualValue ?? $calculation->value;
            if ($value === null) {
                throw new JournalException('Требуется значение итоговой оценки.');
            }
            $mark = Mark::query()->create(attributes: [
                'school_id' => $subject->schoolId,
                'student_id' => $input->studentId,
                'class_subject_id' => $input->classSubjectId,
                'class_session_id' => null,
                'assignment_id' => null,
                'submission_id' => null,
                'term_id' => null,
                'academic_year_id' => $input->academicYearId,
                'mark_kind' => $input->kind,
                'value' => $value,
                'numeric_value' => $value === 'н/а' ? null : $this->values->numericValue(scaleId: $scale->id, value: $value),
                'scale_id' => $scale->id,
                'category_id' => null,
                'weight' => 1,
                'comment' => null,
                'graded_by' => $input->actorId,
                'source' => 'manual',
                'ai_task_id' => null,
                'corrects_mark_id' => null,
            ]);
            $this->events->publish(class: FinalMarkFinalized::class, payload: ['mark_id' => $mark->id, 'student_id' => $input->studentId, 'academic_year_id' => $input->academicYearId, 'kind' => $input->kind], actorId: $input->actorId);

            return new MarkData(id: $mark->id, rootId: $mark->id, studentId: $input->studentId, value: $mark->value, correctsMarkId: null);
        });
    }

    public function correct(string $markId, string $value, string $actorId): MarkData
    {
        return DB::transaction(callback: function () use ($markId, $value, $actorId): MarkData {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['statement-corrections:'.app(TenantContext::class)->key()->storedId()]);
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
            $this->archive->correct(before: $mark, after: $corrected, actorId: $actorId);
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

        $roots = ModelSnapshot::stringList(Mark::query()
            ->where(column: 'student_id', operator: '=', value: $studentId)
            ->where(column: 'class_subject_id', operator: '=', value: $subjectId)
            ->where(column: 'term_id', operator: '=', value: $termId)
            ->whereIn('mark_kind', ['current', 'homework', 'test', 'quiz'])
            ->whereNull('corrects_mark_id')
            ->pluck('id')
            ->all());
        $leafIds = array_map(fn (MarkData $mark): string => $mark->id, $this->effective->effective(rootIds: $roots));
        $marks = Mark::query()->whereIn('id', $leafIds)->get();
        /** @var array<string, GradeCategory> $categories */
        $categories = GradeCategory::query()->whereIn('id', $marks->pluck('category_id')->filter()->all())->get()->keyBy('id')->all();
        $input = $this->applyRetakeRule(
            marks: array_values($marks->all()),
            categories: $categories,
            rule: $this->settingString(key: 'jrn.retake_counting_rule', schoolId: $schoolId, classSubjectId: $subjectId),
        );
        $scale = GradeScale::query()->findOrFail($scaleId);

        return $this->calculator->term(
            scale: $scale,
            marks: $input,
            weighting: $this->settingString(key: 'jrn.term_calculation_weighting', schoolId: $schoolId),
            rounding: $this->settingString(key: 'jrn.grade_rounding_mode', schoolId: $schoolId),
            passFailRule: $this->settingString(key: 'jrn.pass_fail_term_rule', schoolId: $schoolId),
        );
    }

    private function finalCalculation(FinalMarkInput $input, GradeScale $scale, string $schoolId): TermMarkCalculation
    {
        if ($input->kind === 'exam') {
            return $input->manualValue === null
                ? TermMarkCalculation::blocked('Для экзамена требуется проверенный ручной ввод.')
                : new TermMarkCalculation(value: $input->manualValue, numericValue: $this->values->numericValue(scaleId: $scale->id, value: $input->manualValue));
        }
        if ($input->termIds === []) {
            return TermMarkCalculation::blocked('Для годовой оценки требуется непустой набор итогов периодов.');
        }
        foreach (array_values(array_unique($input->termIds)) as $termId) {
            $term = $this->subjects->term(termId: $termId);
            if ($term === null || $term->schoolId !== $schoolId || $term->academicYearId !== $input->academicYearId) {
                throw new JournalException('Период не относится к школе и учебному году годовой оценки.');
            }
        }
        $roots = ModelSnapshot::stringList(Mark::query()
            ->where(column: 'student_id', operator: '=', value: $input->studentId)
            ->where(column: 'class_subject_id', operator: '=', value: $input->classSubjectId)
            ->whereIn('term_id', $input->termIds)
            ->where(column: 'mark_kind', operator: '=', value: 'term')
            ->whereNull('corrects_mark_id')
            ->pluck('id')
            ->all());
        $leaves = $this->effective->effective(rootIds: $roots);
        if (count($leaves) !== count(array_unique($input->termIds))) {
            return TermMarkCalculation::blocked('Для годовой оценки требуются действующие итоги всех выбранных периодов.');
        }
        $numerics = [];
        foreach ($this->marksInOrder(array_map(static fn (MarkData $leaf): string => $leaf->id, array_values($leaves))) as $mark) {
            if ($mark->numeric_value === null) {
                return TermMarkCalculation::blocked('Для годовой оценки требуется числовой итог периода.');
            }
            $numerics[] = $mark->numeric_value;
        }
        $examNumeric = $this->examNumericValue(input: $input);

        return $this->calculator->year(
            scale: $scale,
            numerics: $numerics,
            rounding: $this->settingString(key: 'jrn.grade_rounding_mode', schoolId: $schoolId),
            method: $this->settingString(key: 'jrn.year_calculation_method', schoolId: $schoolId),
            examNumericValue: $examNumeric,
            examWeight: $this->settingString(key: 'jrn.exam_weight_in_year', schoolId: $schoolId),
        );
    }

    /**
     * @param  list<Mark>  $marks
     * @param  array<string, GradeCategory>  $categories
     * @return list<array{value: string, numeric_value: string|null, weight: string|int|float, category_weight: string|int|float|null}>
     */
    private function applyRetakeRule(array $marks, array $categories, string $rule): array
    {
        if (! in_array($rule, ['latest_attempt', 'best_attempt', 'average_attempts'], true)) {
            throw new InvalidArgumentException('Неизвестное правило пересдачи.');
        }
        $submissions = Submission::query()->whereIn('id', array_values(array_filter(array_map(fn (Mark $mark): ?string => $mark->submission_id, $marks))))->get()->keyBy('id');
        $groups = [];
        foreach ($marks as $mark) {
            $submission = $mark->submission_id === null ? null : $submissions->get($mark->submission_id);
            $attempt = $submission === null ? 0 : $submission->attempt;
            $groups[$submission === null ? "mark:{$mark->id}" : "assignment:{$submission->assignment_id}"][] = [$mark, $attempt];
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

    /**
     * @param  list<string>  $classSubjectIds
     * @return list<string>
     */
    private function authorizedSubjectIds(string $studentId, string $termId, array $classSubjectIds, string $actorId): array
    {
        $selected = array_values(array_unique(array_filter($classSubjectIds, static fn (string $id): bool => $id !== '')));
        if ($selected === []) {
            throw new JournalException('Для финализации требуется непустая область преподаваний.');
        }
        $available = array_flip($this->teachings->ids(studentId: $studentId, termId: $termId));
        foreach ($selected as $subjectId) {
            if (! isset($available[$subjectId])) {
                throw new JournalException('Выбранное преподавание не относится к ученику в этом периоде.');
            }
            // Validate every element before any terminal mark is created: an admin batch is atomic,
            // and a teacher cannot smuggle a foreign subject through partial filtering.
            $this->policy->write(actorId: $actorId, subjectId: $subjectId);
        }

        sort($selected);

        return $selected;
    }

    /**
     * @param  list<string>  $ids
     * @return list<Mark>
     */
    private function marksInOrder(array $ids): array
    {
        $loaded = [];
        foreach (array_chunk($ids, 200) as $batch) {
            foreach (Mark::query()->whereIn('id', $batch)->get() as $mark) {
                $loaded[$mark->id] = $mark;
            }
        }
        $marks = [];
        foreach ($ids as $id) {
            $mark = $loaded[$id] ?? null;
            if (! $mark instanceof Mark) {
                throw (new ModelNotFoundException)->setModel(Mark::class, [$id]);
            }
            $marks[] = $mark;
        }

        return $marks;
    }

    private function examNumericValue(FinalMarkInput $input): ?string
    {
        if ($input->examMarkId === null) {
            return null;
        }

        $given = Mark::query()->whereKey($input->examMarkId)
            ->where(column: 'student_id', operator: '=', value: $input->studentId)
            ->where(column: 'class_subject_id', operator: '=', value: $input->classSubjectId)
            ->where(column: 'academic_year_id', operator: '=', value: $input->academicYearId)
            ->where(column: 'mark_kind', operator: '=', value: 'exam')
            ->first();
        if ($given === null) {
            throw new JournalException('Экзаменационная оценка недоступна или не относится к этому ученику и преподаванию.');
        }

        $rootId = $this->effective->roots(markIds: [$input->examMarkId])[$input->examMarkId] ?? null;
        if ($rootId === null) {
            throw new JournalException('Экзаменационная оценка недоступна или не относится к этому ученику и преподаванию.');
        }

        $leaf = $this->effective->effective(rootIds: [$rootId])[$rootId] ?? null;
        if ($leaf === null) {
            throw new JournalException('Экзаменационная оценка недоступна или не относится к этому ученику и преподаванию.');
        }

        return Mark::query()->findOrFail($leaf->id)->numeric_value;
    }

    private function settingString(string $key, string $schoolId, ?string $classSubjectId = null): string
    {
        $scopeIds = ['school' => $schoolId];
        if ($classSubjectId !== null) {
            $scopeIds['class_subject'] = $classSubjectId;
        }
        $value = $this->settings->resolve(key: $key, scopeIds: $scopeIds);
        if (! is_string($value)) {
            throw new InvalidArgumentException("Setting [{$key}] must resolve to a string.");
        }

        return $value;
    }
}
