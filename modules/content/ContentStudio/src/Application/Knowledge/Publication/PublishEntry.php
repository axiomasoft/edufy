<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\StateMachine\StateMachinePort;

final readonly class PublishEntry
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private KbPublishContext|false|null $publishContext = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $entryId, string $actorId, array $payload): string
    {
        OwnerAdmission::require('content.application.knowledge.publication.publishentry.execute');
        OwnerAdmission::resolve($this->publishContext, KbPublishContext::class)->reset();

        return OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
            edge: 'kb_entry.publish',
            subjectType: 'kb_entry',
            subjectId: $entryId,
            actorId: $actorId,
            payload: [...$payload, '_actor_id' => $actorId],
        );
    }
}
