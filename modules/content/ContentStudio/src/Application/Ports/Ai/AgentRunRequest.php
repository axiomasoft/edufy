<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/AgentRunRequest (owner: ai); requires the owning protocol configuration. */
final readonly class AgentRunRequest
{
    /**
     * @param  array<string, mixed>  $input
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
    ) {}
}
