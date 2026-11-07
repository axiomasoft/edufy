<?php

declare(strict_types=1);

namespace AiCore\Contracts\Lessons;

/**
 * SB2: School subject, audience, and cross-class learner class proof port.
 */
interface LessonSubjectAudiencePort
{
    /**
     * @return array{
     *     status: string,
     *     reason: ?string,
     *     school_id: string,
     *     learner_id: string,
     *     class_subject_id: string,
     *     discipline_id: ?string,
     *     class_id: ?string,
     *     group_id: ?string,
     *     teacher_id: ?string,
     *     ai_enabled: bool,
     *     teaching_revision: string,
     *     observed_at: string
     * }
     */
    public function observeSubjectAudience(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        string $lessonDate,
        ?string $expectedTeachingRevision = null,
    ): array;
}
