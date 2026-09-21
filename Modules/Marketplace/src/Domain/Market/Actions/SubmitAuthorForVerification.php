<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class SubmitAuthorForVerification
{
    public function __construct(private StateMachinePort $machines, private TenantContext $tenant) {}

    public function handle(string $profileId, string $actorId): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->machines->fire(
            edge: 'author.submit',
            subjectType: 'mkt_author_profile',
            subjectId: $profileId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }

    /** @param array<string, mixed> $subject */
    public function recorded(array $subject): null
    {
        return null;
    }

    public function archive(string $profileId, string $actorId): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->machines->fire(
            edge: 'author.archive',
            subjectType: 'mkt_author_profile',
            subjectId: $profileId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }
}
