<?php

declare(strict_types=1);

namespace AiCore\Contracts\Lessons;

/**
 * SB3: Timetable schedule slot, valid_to boundary, and revision fence port.
 */
interface LessonTimetableSlotPort
{
    /**
     * @return array{
     *     status: string,
     *     reason: ?string,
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
     *     held: bool
     * }
     */
    public function observeTimetableSlot(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        string $lessonDate,
        ?string $periodId = null,
        ?string $expectedScheduleRevision = null,
    ): array;
}
