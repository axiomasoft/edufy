<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use Edufy\Kernel\StateMachine\StateMachinePort;

final readonly class SubmitEntry
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private KbSubmitPrescreenContext|false|null $submitContext = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $entryId, string $actorId, array $payload = []): string
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.knowledge.publication.submitentry.execute');
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->submitContext, \ContentStudio\Application\Knowledge\Publication\KbSubmitPrescreenContext::class)->reset();

        return \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: 'kb_entry.submit',
            subjectType: 'kb_entry',
            subjectId: $entryId,
            actorId: $actorId,
            payload: $payload,
        );
    }
}
