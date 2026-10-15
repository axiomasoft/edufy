<?php

declare(strict_types=1);

namespace Tutoring\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Tutoring\Application\Ports\Ai\TutorSessions;

/** C3.2: learning is skeleton_not_implemented; no use case calls ai yet. Every call throws before any SQL/IO. */
final class AiTutorSessions implements TutorSessions
{
    public function start(string $accountId, string $topicId): string
    {
        throw new CapabilityUnavailable('learning.ai.tutor_sessions.start', 'ai', 'skeleton_not_implemented');
    }
}
