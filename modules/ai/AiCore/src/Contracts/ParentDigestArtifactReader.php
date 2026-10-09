<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface ParentDigestArtifactReader
{
    public function forTask(string $taskId, string $agentCode): ParentDigestArtifactData;
}
