<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** AI consumer port: agent credit prices and AI task provenance (agent/model, prompt hash) for production manifests; owning protocol configuration is required instead of direct AiCore AiAgent/AiTask/AiTaskPayload reads. */
interface ProductionProvenance
{
    public function agentCreditPrice(string $agentCode): ?string;

    public function taskSummaries(array $taskIds): array;

    public function promptHashes(array $taskIds): array;
}
