<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable;

use Analytics\Application\Ports\Ai\ParentDigestArtifactData;
use Analytics\Application\Ports\Ai\ParentDigestArtifactReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: ai capability is not available in the school service until pending:C4.2; every call throws before any SQL/IO. */
final class AiParentDigestArtifactReader implements ParentDigestArtifactReader
{
    public function forTask(string $taskId, string $agentCode): ParentDigestArtifactData
    {
        throw new CapabilityUnavailable('school.ai.parent_digest_artifact_reader.forTask', 'ai', 'pending:school.ai.parent_digest_artifact_reader.forTask');
    }
}
