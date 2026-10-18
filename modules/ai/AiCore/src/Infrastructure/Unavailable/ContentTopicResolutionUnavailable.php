<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Contracts\TopicRef;
use AiCore\Contracts\TopicResolutionPort;
use Edufy\Runtime\CapabilityUnavailable;

/** Content owns topics; the ai-side wire client lands with C4.3. Until then every call refuses before any IO. */
final class ContentTopicResolutionUnavailable implements TopicResolutionPort
{
    public function resolveByKey(string $topicKey): ?TopicRef
    {
        throw new CapabilityUnavailable('ai.content.topic_resolution.resolve_by_key', 'content', 'pending:ai.content.topic_resolution.resolve_by_key');
    }

    public function resolveById(string $topicId): ?TopicRef
    {
        throw new CapabilityUnavailable('ai.content.topic_resolution.resolve_by_id', 'content', 'pending:ai.content.topic_resolution.resolve_by_id');
    }
}
