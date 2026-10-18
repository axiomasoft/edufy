<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Contracts\SessionKnowledgePort;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class ContentSessionKnowledgeUnavailable implements SessionKnowledgePort
{
    public function forTopic(string $topicId, ?string $schoolId, ?string $classId): array
    {
        throw new CapabilityUnavailable('ai.content.session_knowledge.for_topic', 'content', 'pending:ai.content.session_knowledge.for_topic');
    }
}
