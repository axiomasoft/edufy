<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use ContentStudio\Infrastructure\Composition\OwnerAdmission;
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
        OwnerAdmission::require('content.application.knowledge.publication.submitentry.execute');
        $context = OwnerAdmission::resolve($this->submitContext, KbSubmitPrescreenContext::class);
        $context->reset();
        $context->remember(app(KbPublicationBinding::class)->prepare($entryId));

        try {
            return OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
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
