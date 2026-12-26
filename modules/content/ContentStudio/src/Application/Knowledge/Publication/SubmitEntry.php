<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class SubmitEntry
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private KbSubmitPrescreenContext|false|null $submitContext = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $entryId, string $actorId, array $payload = []): string
    {
        RuntimeOwnerAdmission::requireFor('content.application.knowledge.publication.submitentry.execute', 'content');
        $context = RuntimeOwnerAdmission::resolveCollaborator($this->submitContext, KbSubmitPrescreenContext::class);
        $context->reset();
        $context->remember(app(KbPublicationBinding::class)->prepare($entryId));

        try {
            return RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
                edge: 'kb_entry.submit',
                subjectType: 'kb_entry',
                subjectId: $entryId,
                actorId: $actorId,
                payload: $payload,
            );
        } finally {
            $context->reset();
        }
    }
}
