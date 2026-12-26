<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class PublishEntry
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private KbPublishContext|false|null $publishContext = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $entryId, string $actorId, array $payload): string
    {
        RuntimeOwnerAdmission::requireFor('content.application.knowledge.publication.publishentry.execute', 'content');
        $context = RuntimeOwnerAdmission::resolveCollaborator($this->publishContext, KbPublishContext::class);
        $context->reset();
        $context->prescreen = app(KbPublicationBinding::class)->prepare($entryId, publishing: true);

        try {
            return RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
                edge: 'kb_entry.publish',
                subjectType: 'kb_entry',
                subjectId: $entryId,
                actorId: $actorId,
                payload: [...$payload, '_actor_id' => $actorId],
            );
        } finally {
            $context->reset();
        }
    }
}
