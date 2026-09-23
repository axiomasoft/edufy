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
        private GroupMembershipGate $gate,
        private SocialPort $social,
        private SocialEvents $events,
    ) {}

    public function handle(string $userId, SocialGroupRef $groupRef, ?string $schoolId = null): void
    {
        $this->gate->authorizeJoin(userId: $userId, schoolId: $schoolId);
        $this->social->joinGroup(groupRef: $groupRef, userId: $userId);

        $this->events->publish(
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
