<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Lessons\LessonAssignmentSourcePort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailableLessonAssignmentSource implements LessonAssignmentSourcePort
{
    public function observeAssignmentSource(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $assignmentId,
        ?string $expectedAssignmentRevision = null,
    ): array {
        throw new CapabilityUnavailable(
            'ai.school.lesson_assignment_source.read',
            'school',
            'sb4_journal_assignment_student_source_unavailable',
        );
    }
}
