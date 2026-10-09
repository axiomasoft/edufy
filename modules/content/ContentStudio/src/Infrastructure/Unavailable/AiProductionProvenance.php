<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Ai\ProductionProvenance;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: ai capability is not available in the content service until pending:C4.2; every call throws before any SQL/IO. */
final class AiProductionProvenance implements ProductionProvenance
{
    public function agentCreditPrice(string $agentCode): ?string
    {
        throw new CapabilityUnavailable('content.ai.production_provenance.agentCreditPrice', 'ai', 'pending:C4.2');
    }

    public function taskSummaries(array $taskIds): array
    {
        throw new CapabilityUnavailable('content.ai.production_provenance.taskSummaries', 'ai', 'pending:C4.2');
    }

    public function promptHashes(array $taskIds): array
    {
        throw new CapabilityUnavailable('content.ai.production_provenance.promptHashes', 'ai', 'pending:C4.2');
    }
}
