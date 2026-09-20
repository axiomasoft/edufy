<?php

declare(strict_types=1);

namespace Social\Application\Groups;

use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Social\Application\Resolvers\ActorResolver;
use Social\Application\SocialGateException;

final readonly class GroupMembershipGate
{
    public function __construct(
        private ActorResolver $actors,
        private ConsentService $consents,
    ) {}

    public function authorizeJoin(string $userId, ?string $schoolId): void
    {
        $actor = $this->actors->resolve(userId: $userId, schoolId: $schoolId);

        if (! $actor->isMinor()) {
            return;
        }

        $consent = $this->consents->current(
            studentId: $userId,
            type: 'social_participation',
            scope: ConsentScope::School,
            schoolId: $schoolId,
        );

        if ($consent === null || ! $consent->granted) {
            throw new SocialGateException('social_participation consent is required for minor group membership.');
        }
    }
}
