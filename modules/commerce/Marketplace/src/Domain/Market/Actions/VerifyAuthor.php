<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Services\MarketNotice;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class VerifyAuthor
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
        private MarketNotice|false|null $notice = null,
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
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.verifyauthor.recorded');
        MktAuthorProfile::query()->whereKey($profileId)->update([
            'verified_by' => $actorId,
            'verified_at' => now(),
        ]);
        \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->notice, \Marketplace\Domain\Market\Services\MarketNotice::class)->authorVerified(profileId: $profileId, actorId: $actorId);

        return null;
    }

    private function transition(string $edge, string $profileId, string $actorId): string
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.verifyauthor.transition');
        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: $edge,
            subjectType: 'mkt_author_profile',
            subjectId: $profileId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }
}
