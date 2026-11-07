<?php

declare(strict_types=1);

namespace AiCore\Contracts\Lessons;

/**
 * SB1: External knowkit / Content Lesson Pack and curriculum producer port.
 */
interface LessonPackProducerPort
{
    /**
     * @return array{
     *     status: string,
     *     reason: ?string,
     *     pack_id: ?string,
     *     topic_id: string,
     *     entry_id: string,
     *     section_index: int,
     *     material_revision: int,
     *     content_hash: ?string,
     *     text: ?string,
     *     observed_at: string
     * }
     */
    public function readLessonPack(
        string $actorId,
        string $learnerId,
        ?string $schoolId,
        string $classId,
        string $topicId,
        string $entryId,
        int $sectionIndex,
        int $requestedRevision,
    ): array;
}
