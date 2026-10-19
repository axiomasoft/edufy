<?php

declare(strict_types=1);

namespace AiCore\Contracts;

/** Native AI-local callback boundary; this contract is never serialized or shared with another service. */
interface PersonalArtifactLock
{
    public function synchronized(string $studentId, callable $operation): mixed;
}
