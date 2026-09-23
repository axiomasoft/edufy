<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use Platform\Contracts\StateMachinePort;

final readonly class RejectEntry
{
    public function __construct(private StateMachinePort $machines) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $entryId, string $actorId, array $payload = []): string
    {
        return $this->machines->fire(
            edge: 'kb_entry.reject',
            subjectType: 'kb_entry',
            subjectId: $entryId,
            actorId: $actorId,
            payload: $payload,
        );
    }
}
