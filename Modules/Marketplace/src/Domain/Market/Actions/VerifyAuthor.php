<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Services\MarketNotice;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class VerifyAuthor
{
    public function __construct(
        private StateMachinePort $machines,
        private TenantContext $tenant,
        private MarketNotice $notice,
    ) {}

    public function handle(string $profileId, string $actorId): string
    {
        return $this->transition(edge: 'author.verify', profileId: $profileId, actorId: $actorId);
    }

    public function reinstate(string $profileId, string $actorId): string
    {
        return $this->transition(edge: 'author.reinstate', profileId: $profileId, actorId: $actorId);
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    public function recorded(array $subject, ?string $actorId): null
    {
        $profileId = $subject['id'] ?? null;
        if (! is_string($profileId)) {
            return null;
        }
        MktAuthorProfile::query()->whereKey($profileId)->update([
            'verified_by' => $actorId,
            'verified_at' => now(),
        ]);
        $this->notice->authorVerified(profileId: $profileId, actorId: $actorId);

        return null;
    }

    private function transition(string $edge, string $profileId, string $actorId): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->machines->fire(
            edge: $edge,
            subjectType: 'mkt_author_profile',
            subjectId: $profileId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }
}
