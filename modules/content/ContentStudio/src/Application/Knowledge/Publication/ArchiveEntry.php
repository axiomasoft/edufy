<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class ArchiveEntry
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $entryId, ?string $actorId = null, array $payload = []): string
    {
        RuntimeOwnerAdmission::requireFor('content.application.knowledge.publication.archiveentry.execute', 'content');

        return RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
            edge: 'kb_entry.archive',
            subjectType: 'kb_entry',
            subjectId: $entryId,
            actorId: $actorId,
            payload: $payload,
        );
    }
}
