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
        private ActorResolver|false|null $actors = null,
        private ConsentService|false|null $consents = null,
    ) {}

    public function authorizeJoin(string $userId, ?string $schoolId): void
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.groups.groupmembershipgate.authorizeJoin');
        $actor = \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->actors, \Social\Application\Resolvers\ActorResolver::class)->resolve(userId: $userId, schoolId: $schoolId);

        if (! $actor->isMinor()) {
            return;
        }

        $consent = \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->consents, \Identity\Contracts\ConsentService::class)->current(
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
