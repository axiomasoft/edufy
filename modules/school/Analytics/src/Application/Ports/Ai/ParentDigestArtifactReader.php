<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/ParentDigestArtifactReader (owner: ai); owning AI protocol pending. */
interface ParentDigestArtifactReader
{
    public function forTask(string $taskId, string $agentCode): ParentDigestArtifactData;
}
