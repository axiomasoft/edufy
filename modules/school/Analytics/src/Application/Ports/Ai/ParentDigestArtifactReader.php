<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/ParentDigestArtifactReader (owner: ai); disposition pending:C4.2 (A2.5). */
interface ParentDigestArtifactReader
{
    public function forTask(string $taskId, string $agentCode): ParentDigestArtifactData;
}
