<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable;

use Analytics\Application\Ports\Ai\ParentDigestArtifactData;
use Analytics\Application\Ports\Ai\ParentDigestArtifactReader;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class AiParentDigestArtifactReader implements ParentDigestArtifactReader
{
    public function forTask(string $taskId, string $agentCode): ParentDigestArtifactData
    {
        throw new CapabilityUnavailable('school.ai.parent_digest_artifact_reader.forTask', 'ai', 'pending:school.ai.parent_digest_artifact_reader.forTask');
    }
}
