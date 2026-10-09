<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface LibrarySegmentPort
{
    public function resolveForTopic(string $topicId): ?LibrarySegment;
}
