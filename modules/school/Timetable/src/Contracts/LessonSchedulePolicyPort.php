<?php

declare(strict_types=1);

namespace Timetable\Contracts;

/**
 * External SB3 schedule revision and valid_to endpoint policy port.
 */
interface LessonSchedulePolicyPort
{
    /**
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     valid_to_rule: string,
     *     timezone?: ?string,
     *     schedule_complete?: bool
     * }
     */
    public function resolveSchedulePolicy(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        string $lessonDate,
        ?string $periodId = null,
    ): array;
}
