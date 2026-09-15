<?php

declare(strict_types=1);

namespace Journal\Infrastructure;

use Journal\Contracts\NotificationAudienceReader as Reader;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\ClassSession;
use SchoolOrg\Contracts\ClassSubjectStudentReader;

final readonly class NotificationAudienceReader implements Reader
{
    public function __construct(private ClassSubjectStudentReader $students) {}

    public function studentsForLesson(string $sessionId): array
    {
        $session = ClassSession::query()->find($sessionId);

        return $session === null ? [] : $this->students->studentIds(classSubjectId: $session->class_subject_id);
    }

    public function studentsForAssignment(string $assignmentId): array
    {
        $assignment = Assignment::query()->find($assignmentId);
        if ($assignment === null) {
            return [];
        }

        if ($assignment->student_id !== null) {
            return [$assignment->student_id];
        }

        return $this->students->studentIds(classSubjectId: $assignment->class_subject_id);
    }
}
