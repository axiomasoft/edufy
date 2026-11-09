<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface BehaviorWriter
{
    public function record(string $studentId, string $sessionId, string $kind, string $text, string $actorId, ?bool $visibleToParent = null): string;
}
