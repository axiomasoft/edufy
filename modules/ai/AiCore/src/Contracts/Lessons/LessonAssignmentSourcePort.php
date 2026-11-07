<?php

declare(strict_types=1);

namespace AiCore\Contracts\Lessons;

/**
 * SB4: Journal assignment student-source protocol port.
 */
interface LessonAssignmentSourcePort
{
    /**
     * @return array{
     *     status: string,
     *     reason: ?string,
     *     school_id: string,
     *     assignment_id: string,
     *     class_subject_id: ?string,
     *     class_id: ?string,
     *     group_id: ?string,
     *     topic_id: ?string,
     *     entry_id: ?string,
     *     assignment_revision: string,
     *     observed_at: string
     * }
     */
    public function observeAssignmentSource(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $assignmentId,
        ?string $expectedAssignmentRevision = null,
    ): array;
}
