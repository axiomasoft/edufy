<?php

declare(strict_types=1);

namespace Timetable\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Timetable\Contracts\LessonSchedulePolicyPort;

final readonly class UnavailableLessonSchedulePolicy implements LessonSchedulePolicyPort
{
    public function resolveSchedulePolicy(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        string $lessonDate,
        ?string $periodId = null,
    ): array {
        throw new CapabilityUnavailable(
            'school.timetable.lesson_schedule_policy',
            'school',
            'sb3_schedule_revision_and_endpoint_policy_unavailable',
        );
    }
}
