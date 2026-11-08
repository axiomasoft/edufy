<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Lessons\LessonPackProducerPort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailableLessonPackProducer implements LessonPackProducerPort
{
    public function readLessonPack(
        string $actorId,
        string $learnerId,
        ?string $schoolId,
        string $classId,
        string $topicId,
        string $entryId,
        int $sectionIndex,
        int $requestedRevision,
    ): array {
        throw new CapabilityUnavailable(
            'ai.content.lesson_pack.read',
            'content',
            'sb1_content_lesson_pack_producer_unavailable',
        );
    }
}
