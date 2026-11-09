<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Lessons\LessonTimetableSlotPort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailableLessonTimetableSlot implements LessonTimetableSlotPort
{
    public function observeTimetableSlot(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        string $lessonDate,
        ?string $periodId = null,
        ?string $expectedScheduleRevision = null,
    ): array {
        throw new CapabilityUnavailable(
            'ai.school.lesson_timetable_slot.read',
            'school',
            'sb3_schedule_revision_and_endpoint_policy_unavailable',
        );
    }
}
