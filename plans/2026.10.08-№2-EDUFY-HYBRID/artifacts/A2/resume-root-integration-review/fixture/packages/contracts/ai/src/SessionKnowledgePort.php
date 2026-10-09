<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface SessionKnowledgePort
{
    /**
     * @return array{text: string, trace: list<array{entry_id: string, scope: string, mode: string, order: int}>}
     */
    public function forTopic(string $topicId, ?string $schoolId, ?string $classId): array;
}
