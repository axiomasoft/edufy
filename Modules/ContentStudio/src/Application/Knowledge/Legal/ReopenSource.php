<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Legal;

use Platform\Contracts\StateMachinePort;

final readonly class ReopenSource
{
    public function __construct(private StateMachinePort $machines) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $sourceId, string $actorId, array $payload = []): void
    {
        $this->machines->fire(
            edge: 'kb_source.reopen',
            subjectType: 'kb_source',
            subjectId: $sourceId,
            actorId: $actorId,
            payload: $payload,
        );
    }
}
