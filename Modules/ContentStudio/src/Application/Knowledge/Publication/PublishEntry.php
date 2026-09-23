<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use Platform\Contracts\StateMachinePort;

final readonly class PublishEntry
{
    public function __construct(
        private StateMachinePort $machines,
        private KbPublishContext $publishContext,
    ) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $entryId, string $actorId, array $payload): string
    {
        $this->publishContext->reset();

        return $this->machines->fire(
            edge: 'kb_entry.publish',
            subjectType: 'kb_entry',
            subjectId: $entryId,
            actorId: $actorId,
            payload: [...$payload, '_actor_id' => $actorId],
        );
    }
}
