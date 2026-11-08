<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Lessons\LessonProcessingAdmissionPort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailableLessonProcessingAdmission implements LessonProcessingAdmissionPort
{
    public function assertLessonBindingAdmitted(
        string $actorId,
        string $learnerId,
        ?string $schoolId,
        string $branch,
        string $purpose = 'ai.lesson_binding.prepare',
    ): array {
        throw new CapabilityUnavailable(
            'ai.lessons.processing_admission',
            'identity',
            'sb6_lesson_processing_admission_unavailable',
        );
    }
}
