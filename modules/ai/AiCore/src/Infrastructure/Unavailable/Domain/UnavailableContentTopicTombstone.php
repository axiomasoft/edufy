<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Lifecycle\ContentTopicTombstonePort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailableContentTopicTombstone implements ContentTopicTombstonePort
{
    public function verifyTopicDeletionTombstone(
        string $topicId,
        int $deletionRevision,
    ): array {
        throw new CapabilityUnavailable(
            'ai.content.topic_tombstone',
            'content',
            'ld5_content_topic_tombstone_unavailable',
        );
    }
}
