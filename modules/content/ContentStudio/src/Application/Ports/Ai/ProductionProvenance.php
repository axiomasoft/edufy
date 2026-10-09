<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** A2.5 consumer port (ai capability, pending:C4.2): agent credit prices and AI task provenance (agent/model, prompt hash) for production manifests (replaces direct reads of AiCore AiAgent/AiTask/AiTaskPayload) */
interface ProductionProvenance
{
    public function agentCreditPrice(string $agentCode): ?string;

    public function taskSummaries(array $taskIds): array;

    public function promptHashes(array $taskIds): array;
}
