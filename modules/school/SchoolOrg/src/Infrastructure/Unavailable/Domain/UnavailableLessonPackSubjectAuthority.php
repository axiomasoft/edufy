<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Contracts\LessonPackSubjectAuthorityPort;

final readonly class UnavailableLessonPackSubjectAuthority implements LessonPackSubjectAuthorityPort
{
    public function authorizeSubjectAudience(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        ?string $classId,
        ?string $groupId,
        string $lessonDate,
        string $purpose = 'school.lesson_pack.subject_audience',
    ): array {
        throw new CapabilityUnavailable(
            'school.lesson_pack.subject_audience',
            'school',
            'sb2_school_subject_audience_authority_unavailable',
        );
    }
}
