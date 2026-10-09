<?php

declare(strict_types=1);

namespace Contingent\Application\Promotion;

use Contingent\Application\Support\TypedArray;
use Contingent\Contracts\EnrollmentService;
use Contingent\Contracts\PromotionProcess;
use Contingent\Contracts\StudentAcademicRecordReader;
use Contingent\Domain\Events\PromotionApplied;
use Contingent\Domain\Fsm\PromotionState;
use Contingent\Domain\Models\PromotionFact;
use Contingent\Domain\Models\SchoolEnrollment;
use LogicException;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Contracts\SchoolClassReader;

final readonly class PromotionProcessHandler implements PromotionProcess
{
    public function __construct(
        private SchoolClassReader $classes,
        private PromotionState $state,
        private StateMachinePort $machines,
        private EnrollmentService $enrollments,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
        private StudentAcademicRecordReader $records,
    ) {}

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $classEnrollmentId, array $payload, string $actorId): string
    {
        return $this->machines->fire(edge: $edge, subjectType: 'promotion', subjectId: $classEnrollmentId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function promote(array $subject, array $payload): string
    {
        return $this->rollover(subject: $subject, payload: $payload, outcome: 'promoted');
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function retain(array $subject, array $payload): string
    {
        return $this->rollover(subject: $subject, payload: $payload, outcome: 'retained');
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function graduate(array $subject, array $payload): string
    {
        $date = $this->date($payload);
        $this->enrollments->closeClassEnrollment(classEnrollmentId: $this->id($subject, 'id'), leftAt: $date, leftReason: 'year_end', exitOrderId: TypedArray::optionalString($payload, 'exit_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
        $school = SchoolEnrollment::query()->where(column: 'student_id', operator: '=', value: $this->id($subject, 'student_id'))->where(column: 'school_id', operator: '=', value: $this->id($subject, 'school_id'))->whereIn(column: 'status', values: ['active', 'academic_leave'])->firstOrFail();
        $this->enrollments->closeSchoolEpisode(enrollmentId: $school->id, leftAt: $date, exitBasis: 'graduation', exitOrderId: TypedArray::optionalString($payload, 'exit_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
        $this->record(subject: $subject, edge: 'promotion.graduate');
        $this->publish(subject: $subject, actorId: $this->actor($payload), outcome: 'graduated');

        return 'graduated';
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function promoteConditionally(array $subject, array $payload): string
    {
        return $this->rollover(subject: $subject, payload: $payload, outcome: 'promoted_conditionally', conditionalPromotion: true);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function clearDebt(array $subject, array $payload): string
    {
        $this->record(subject: $subject, edge: 'promotion.clear_debt', toClassEnrollmentId: $this->id($subject, 'id'));
        $this->publish(subject: $subject, actorId: $this->actor($payload), outcome: 'promoted');

        return 'promoted';
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function rerouteAfterDebt(array $subject, array $payload): string
    {
        $this->record(subject: $subject, edge: 'promotion.reroute_after_debt', toClassEnrollmentId: $this->id($subject, 'id'));
        $this->publish(subject: $subject, actorId: $this->actor($payload), outcome: 'promoted');

        return 'promoted';
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function retainAfterDebt(array $subject, array $payload): string
    {
        $date = $this->date($payload);
        $target = $this->target(subject: $subject, classId: $this->class($payload, 'retained_class_id'), retain: true, afterDebt: true);
        $this->enrollments->closeClassEnrollment(classEnrollmentId: $this->id($subject, 'id'), leftAt: $date, leftReason: 'debt_not_liquidated', exitOrderId: TypedArray::optionalString($payload, 'exit_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
        $classEnrollmentId = $this->enrollments->openClassEnrollment(studentId: $this->id($subject, 'student_id'), schoolId: $this->id($subject, 'school_id'), classId: $target, enrolledAt: $date, entryOrderId: TypedArray::optionalString($payload, 'entry_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
        $this->record(subject: $subject, edge: 'promotion.retain_after_debt', toClassEnrollmentId: $classEnrollmentId);
        $this->publish(subject: $subject, actorId: $this->actor($payload), outcome: 'retained', toClassEnrollmentId: $classEnrollmentId);

        return 'retained';
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function rollover(array $subject, array $payload, string $outcome, bool $conditionalPromotion = false): string
    {
        $deadline = $conditionalPromotion
            ? $this->records->earliestOpenAcademicDebtDeadline(
                studentId: $this->id($subject, 'student_id'),
                academicYearId: $this->source($subject)['academic_year_id'],
            ) ?? throw new LogicException('Conditional promotion requires an open debt deadline.')
            : null;
        $date = $this->date($payload);
        $target = $this->target(subject: $subject, classId: $this->class($payload, 'next_class_id'), retain: $outcome === 'retained');
        $this->enrollments->closeClassEnrollment(classEnrollmentId: $this->id($subject, 'id'), leftAt: $date, leftReason: 'year_end', exitOrderId: TypedArray::optionalString($payload, 'exit_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
        $classEnrollmentId = $this->enrollments->openClassEnrollment(studentId: $this->id($subject, 'student_id'), schoolId: $this->id($subject, 'school_id'), classId: $target, enrolledAt: $date, conditionalPromotion: $conditionalPromotion, entryOrderId: TypedArray::optionalString($payload, 'entry_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
        $edge = match ($outcome) {
            'promoted' => 'promotion.promote',
            'retained' => 'promotion.retain',
            'promoted_conditionally' => 'promotion.promote_conditionally',
            default => throw new LogicException('Unknown promotion outcome.'),
        };
        $this->record(subject: $subject, edge: $edge, toClassEnrollmentId: $classEnrollmentId);
        $this->publish(subject: $subject, actorId: $this->actor($payload), outcome: $outcome, toClassEnrollmentId: $classEnrollmentId, deadlineOn: $deadline);

        return $outcome;
    }

    /** @param array<string, mixed> $subject */
    private function target(array $subject, string $classId, bool $retain, bool $afterDebt = false): string
    {
        $source = $this->source($subject);
        $target = $this->classes->get(classId: $classId);
        $basis = $afterDebt ? $this->state->basis($subject) : null;
        $year = $afterDebt ? $source['academic_year_id'] : $this->classes->nextAcademicYearId(academicYearId: $source['academic_year_id']);
        $grade = $afterDebt ? $basis?->source_grade : $source['grade'] + ($retain ? 0 : 1);
        if ($target === null || $year === null || $grade === null
            || $target->schoolId !== $this->id($subject, 'school_id')
            || $target->academicYearId !== $year
            || $target->grade !== $grade || $target->isActive !== true) {
            throw new LogicException('Target class does not match the promotion year, grade or school.');
        }

        return $classId;
    }

    /** @param array<string, mixed> $subject
     * @return array{academic_year_id: string, grade: int}
     */
    private function source(array $subject): array
    {
        $class = $this->classes->get(classId: $this->id($subject, 'class_id'));
        if ($class === null || $class->schoolId !== $this->id($subject, 'school_id')) {
            throw new LogicException('Source class is unavailable.');
        }

        return ['academic_year_id' => $class->academicYearId, 'grade' => $class->grade];
    }

    /** @param array<string, mixed> $subject */
    private function record(array $subject, string $edge, ?string $toClassEnrollmentId = null): void
    {
        $resolution = in_array($edge, ['promotion.clear_debt', 'promotion.reroute_after_debt', 'promotion.retain_after_debt'], true);
        $source = $this->source($subject);
        $basis = $resolution ? $this->state->basis($subject) : null;
        if ($resolution && $basis === null) {
            throw new LogicException('Conditional promotion basis is missing.');
        }
        PromotionFact::query()->create([
            'school_id' => $this->id($subject, 'school_id'),
            'student_id' => $this->id($subject, 'student_id'),
            'from_enrollment_id' => $this->id($subject, 'id'),
            'to_enrollment_id' => $toClassEnrollmentId,
            'academic_year_id' => $basis->academic_year_id ?? $source['academic_year_id'],
            'source_grade' => $basis->source_grade ?? $source['grade'],
            'stage' => $resolution ? 'debt_resolution' : 'annual',
            'edge' => $edge,
        ]);
    }

    /** @param array<string, mixed> $values */
    private function id(array $values, string $key): string
    {
        return is_string($values[$key] ?? null) ? $values[$key] : throw new LogicException('Missing promotion identity.');
    }

    /** @param array<string, mixed> $subject */
    private function publish(array $subject, string $actorId, string $outcome, ?string $toClassEnrollmentId = null, ?string $deadlineOn = null): void
    {
        $payload = ['student_id' => $this->id($subject, 'student_id'), 'from_class_enrollment_id' => $this->id($subject, 'id'), 'outcome' => $outcome];
        if ($toClassEnrollmentId !== null) {
            $payload['to_class_enrollment_id'] = $toClassEnrollmentId;
        }
        if ($deadlineOn !== null) {
            $payload['deadline_on'] = $deadlineOn;
        }
        $this->events->publish(new PromotionApplied(tenant: $this->tenant, registry: $this->registry, payload: $payload, actor: ['type' => 'user', 'id' => $actorId]));
    }

    /** @param array<string, mixed> $payload */
    private function actor(array $payload): string
    {
        if (! is_string($payload['_actor_id'] ?? null)) {
            throw new LogicException('Требуется инициатор перехода.');
        }

        return $payload['_actor_id'];
    }

    /** @param array<string, mixed> $payload */
    private function class(array $payload, string $key): string
    {
        if (! is_string($payload[$key] ?? null)) {
            throw new LogicException('Требуется класс назначения.');
        }

        return $payload[$key];
    }

    /** @param array<string, mixed> $payload */
    private function date(array $payload): string
    {
        $date = $payload['transitioned_at'] ?? null;
        if (! is_string($date) || ! preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $date)) {
            throw new LogicException('Нужна дата YYYY-MM-DD.');
        }

        return $date;
    }
}
