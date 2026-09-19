<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use Platform\Contracts\StateMachinePort;

final readonly class ArchiveEntry
{
    public function __construct(private StateMachinePort $machines) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $entryId, ?string $actorId = null, array $payload = []): string
    {
        return $this->machines->fire(
            edge: 'kb_entry.archive',
            subjectType: 'kb_entry',
            subjectId: $entryId,
            actorId: $actorId,
            payload: $payload,
        );
    }
}
