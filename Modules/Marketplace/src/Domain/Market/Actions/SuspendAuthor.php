<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Marketplace\Domain\Market\Services\MarketNotice;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class SuspendAuthor
{
    public function __construct(
        private StateMachinePort $machines,
        private TenantContext $tenant,
        private MarketNotice $notice,
    ) {}

    public function handle(string $profileId, string $actorId, string $reason): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->machines->fire(
            edge: 'author.suspend',
            subjectType: 'mkt_author_profile',
            subjectId: $profileId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId, 'reason' => $reason],
        ));
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    public function recorded(array $subject, ?string $actorId): null
    {
        $profileId = $subject['id'] ?? null;
        if (is_string($profileId)) {
            $this->notice->authorSuspended(profileId: $profileId, actorId: $actorId);
        }

        return null;
    }
}
