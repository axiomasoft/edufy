<?php

declare(strict_types=1);

namespace Social\Application\Groups;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Social\Application\Ports\Identity\ConsentScope;
use Social\Application\Ports\Identity\ConsentService;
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
        RuntimeOwnerAdmission::requireFor('community.application.groups.groupmembershipgate.authorizeJoin', 'community');
        $actor = RuntimeOwnerAdmission::resolveCollaborator($this->actors, ActorResolver::class)->resolve(userId: $userId, schoolId: $schoolId);

        if (! $actor->isMinor()) {
            return;
        }

        $consent = RuntimeOwnerAdmission::resolveCollaborator($this->consents, ConsentService::class)->current(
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
