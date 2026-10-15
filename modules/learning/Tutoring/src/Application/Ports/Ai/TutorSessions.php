<?php

declare(strict_types=1);

namespace Tutoring\Application\Ports\Ai;

/** C3.2: consumer port of owner ai (AiCore owns AI sessions and knowledge state). No contract operation yet: unavailable adapter. */
interface TutorSessions
{
    public function start(string $accountId, string $topicId): string;
}
