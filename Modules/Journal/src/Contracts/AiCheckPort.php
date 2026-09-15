<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface AiCheckPort
{
    /** P8 supplies the ai_tasks lifecycle; this consumer port starts its first step only. */
    public function request(string $submissionId, string $actorId): never;
}
