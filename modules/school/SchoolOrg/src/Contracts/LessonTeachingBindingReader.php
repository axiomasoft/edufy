<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface LessonTeachingBindingReader
{
    public function read(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        string $lessonDate,
        ?string $expectedTeachingRevision = null,
    ): LessonTeachingBindingObservation;
}
