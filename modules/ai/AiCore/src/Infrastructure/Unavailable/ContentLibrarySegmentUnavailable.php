<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Contracts\LibrarySegment;
use AiCore\Contracts\LibrarySegmentPort;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class ContentLibrarySegmentUnavailable implements LibrarySegmentPort
{
    public function resolveForTopic(string $topicId): ?LibrarySegment
    {
        throw new CapabilityUnavailable('ai.content.library_segment.resolve_for_topic', 'content', 'pending:ai.content.library_segment.resolve_for_topic');
    }
}
