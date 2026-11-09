<?php

declare(strict_types=1);

namespace AiCore\Contracts\Lessons;

/**
 * SB6: External azguard processing, consent, and deployment admission port for lesson source binding.
 */
interface LessonProcessingAdmissionPort
{
    /**
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     admission_revision: int
     * }
     */
    public function assertLessonBindingAdmitted(
        string $actorId,
        string $learnerId,
        ?string $schoolId,
        string $branch,
        string $purpose = 'ai.lesson_binding.prepare',
    ): array;
}
