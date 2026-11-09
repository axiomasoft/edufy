<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/AgentRunRequest (owner: ai); owning AI protocol pending. */
final readonly class AgentRunRequest
{
    /**
     * @param  array<string, mixed>  $input
     * @param  string|null  $operationId  Consumer-persisted identity, also required in a remote runner's CallContext.
     */
    public function __construct(
        public string $agentCode,
        public string $schoolId,
        public array $input,
        public ?string $subjectType = null,
        public ?string $subjectId = null,
        public ?string $studentId = null,
        public ?string $initiatedBy = null,
        public ?string $creditAccountId = null,
        public ?string $externalSessionId = null,
        public ?string $estimate = null,
        public ?string $operationId = null,
    ) {}
}
