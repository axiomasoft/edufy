<?php

declare(strict_types=1);

namespace Social\Application\Groups;

use Social\Application\SocialEvents;
use Social\Contracts\SocialGroupRef;
use Social\Contracts\SocialPort;
use Social\Domain\Events\GroupMembershipChanged;

final readonly class JoinGroup
{
    public function __construct(
        private GroupMembershipGate|false|null $gate = null,
        private SocialPort|false|null $social = null,
        private SocialEvents|false|null $events = null,
    ) {}

    public function handle(string $userId, SocialGroupRef $groupRef, ?string $schoolId = null): void
    {
        \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->gate, \Social\Application\Groups\GroupMembershipGate::class)->authorizeJoin(userId: $userId, schoolId: $schoolId);
        \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->social, \Social\Contracts\SocialPort::class)->joinGroup(groupRef: $groupRef, userId: $userId);

        \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Social\Application\SocialEvents::class)->publish(
            class: GroupMembershipChanged::class,
            payload: [
                'group_ref' => $groupRef->ref,
                'user_id' => $userId,
                'action' => 'joined',
            ],
            actorId: $userId,
        );
    }
}
