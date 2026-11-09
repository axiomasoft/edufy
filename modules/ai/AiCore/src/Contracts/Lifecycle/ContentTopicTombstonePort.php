<?php

declare(strict_types=1);

namespace AiCore\Contracts\Lifecycle;

/**
 * LD5: External knowkit authoritative Content topic lookup and deletion tombstone port (I23).
 */
interface ContentTopicTombstonePort
{
    /**
     * @return array{
     *     deleted: bool,
     *     topic_id: string,
     *     deletion_revision: int,
     *     replacement_topic_id: ?string
     * }
     */
    public function verifyTopicDeletionTombstone(
        string $topicId,
        int $deletionRevision,
    ): array;
}
