<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Lessons\LessonSubjectAudiencePort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailableLessonSubjectAudience implements LessonSubjectAudiencePort
{
    public function observeSubjectAudience(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        string $lessonDate,
        ?string $expectedTeachingRevision = null,
    ): array {
        throw new CapabilityUnavailable(
            'ai.school.lesson_subject_audience.read',
            'school',
            'sb2_school_subject_audience_authority_unavailable',
        );
    }
}
