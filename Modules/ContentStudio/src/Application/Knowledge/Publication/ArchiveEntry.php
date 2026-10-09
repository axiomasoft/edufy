<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use Edufy\Kernel\StateMachine\StateMachinePort;

final readonly class ArchiveEntry
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $entryId, ?string $actorId = null, array $payload = []): string
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.knowledge.publication.archiveentry.execute');
        return \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: 'kb_entry.archive',
            subjectType: 'kb_entry',
            subjectId: $entryId,
            actorId: $actorId,
            payload: $payload,
        );
    }
}
