<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use Platform\Contracts\StateMachinePort;

final readonly class SubmitEntry
{
    public function __construct(
        private StateMachinePort $machines,
        private KbSubmitPrescreenContext $submitContext,
    ) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $entryId, string $actorId, array $payload = []): string
    {
        $this->submitContext->reset();

        return $this->machines->fire(
            edge: 'kb_entry.submit',
            subjectType: 'kb_entry',
            subjectId: $entryId,
            actorId: $actorId,
            payload: $payload,
        );
    }
}
