<?php

declare(strict_types=1);

namespace Timetable\Contracts;

use LogicException;

final readonly class LessonScheduleSlotObservation
{
    public function __construct(
        public string $status,
        public string $schoolId,
        public string $classSubjectId,
        public string $lessonDate,
        public ?string $periodId,
        public ?string $timetableEntryId,
        public ?string $plannedTeacherId,
        public ?string $effectiveTeacherId,
        public ?string $startsAt,
        public ?string $endsAt,
        public string $validToRule,
        public string $scheduleRevision,
        public string $observedAt,
        public ?string $movedToDate = null,
        public ?string $movedToPeriodId = null,
        public ?string $reason = null,
        public bool $held = false,
    ) {
        if ($this->held) {
            throw new LogicException('Timetable observations represent planned/changed schedule state only and may never claim a lesson was held.');
        }
    }

    /**
     * @return array{
     *     status: string,
     *     school_id: string,
     *     class_subject_id: string,
     *     lesson_date: string,
     *     period_id: ?string,
     *     timetable_entry_id: ?string,
     *     planned_teacher_id: ?string,
     *     effective_teacher_id: ?string,
     *     starts_at: ?string,
     *     ends_at: ?string,
     *     valid_to_rule: string,
     *     schedule_revision: string,
     *     observed_at: string,
     *     moved_to_date: ?string,
     *     moved_to_period_id: ?string,
     *     reason: ?string,
     *     held: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'school_id' => $this->schoolId,
            'class_subject_id' => $this->classSubjectId,
            'lesson_date' => $this->lessonDate,
            'period_id' => $this->periodId,
            'timetable_entry_id' => $this->timetableEntryId,
            'planned_teacher_id' => $this->plannedTeacherId,
            'effective_teacher_id' => $this->effectiveTeacherId,
            'starts_at' => $this->startsAt,
            'ends_at' => $this->endsAt,
            'valid_to_rule' => $this->validToRule,
            'schedule_revision' => $this->scheduleRevision,
            'observed_at' => $this->observedAt,
            'moved_to_date' => $this->movedToDate,
            'moved_to_period_id' => $this->movedToPeriodId,
            'reason' => $this->reason,
            'held' => false,
        ];
    }
}
