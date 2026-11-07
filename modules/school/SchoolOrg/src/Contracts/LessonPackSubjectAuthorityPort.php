<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/**
 * External azguard authority port for SB2 (School subject, audience, and cross-class learner class proof).
 */
interface LessonPackSubjectAuthorityPort
{
    /**
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     resolved_learner_class_ids?: list<string>
     * }
     */
    public function authorizeSubjectAudience(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        ?string $classId,
        ?string $groupId,
        string $lessonDate,
        string $purpose = 'school.lesson_pack.subject_audience',
    ): array;
}
