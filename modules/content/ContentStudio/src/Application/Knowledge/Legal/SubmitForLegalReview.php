<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Legal;

use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\StateMachine\StateMachinePort;

final readonly class SubmitForLegalReview
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $sourceId, string $actorId, array $payload = []): void
    {
        OwnerAdmission::require('content.application.knowledge.legal.submitforlegalreview.execute');
        OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
            edge: 'kb_source.submit_for_review',
            subjectType: 'kb_source',
            subjectId: $sourceId,
            actorId: $actorId,
            payload: $payload,
        );
    }
}
