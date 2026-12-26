<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Services\MarketNotice;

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
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.verifyauthor.recorded', 'commerce');
        MktAuthorProfile::query()->whereKey($profileId)->update([
            'verified_by' => $actorId,
            'verified_at' => now(),
        ]);
        RuntimeOwnerAdmission::resolveCollaborator($this->notice, MarketNotice::class)->authorVerified(profileId: $profileId, actorId: $actorId);

        return null;
    }

    private function transition(string $edge, string $profileId, string $actorId): string
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.verifyauthor.transition', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), fn (): string => RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
            edge: $edge,
            subjectType: 'mkt_author_profile',
            subjectId: $profileId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }
}
