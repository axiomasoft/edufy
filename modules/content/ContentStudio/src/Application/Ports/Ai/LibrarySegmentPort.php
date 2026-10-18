<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/LibrarySegmentPort (owner: ai); requires the owning protocol configuration. */
interface LibrarySegmentPort
{
    public function resolveForTopic(string $topicId): ?LibrarySegment;
}
