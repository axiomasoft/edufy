<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Contracts\SessionKnowledgePort;
use Edufy\Runtime\CapabilityUnavailable;

/** Content owns the knowledge base; the ai-side wire client lands with C4.3. Refuses before any IO. */
final class ContentSessionKnowledgeUnavailable implements SessionKnowledgePort
{
    public function forTopic(string $topicId, ?string $schoolId, ?string $classId): array
    {
        throw new CapabilityUnavailable('ai.content.session_knowledge.for_topic', 'content', 'pending:ai.content.session_knowledge.for_topic');
    }
}
