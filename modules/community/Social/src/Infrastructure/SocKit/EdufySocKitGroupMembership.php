<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Str;
use SocKit\Actors\Contracts\TenantResolver;
use SocKit\Actors\Data\ActorContext;
use SocKit\Audience\Contracts\GroupMembershipResolver;
use SocKit\Audience\Data\GroupRef;

final readonly class EdufySocKitGroupMembership implements GroupMembershipResolver
{
    public function __construct(private WireClient $school, private TenantResolver $tenant) {}

    public function isMember(ActorContext $actor, GroupRef $group): bool
    {
        SocKitWireBoundary::outsideTransaction();
        if ($actor->actor?->type !== 'account' || ! $actor->installation->equals($this->tenant->current()) || ! Str::isUuid($group->value)) {
            return false;
        }
        $id = $actor->installation->id;
        $reply = $this->school->call('school.club_membership.read', [
            'actor_id' => $actor->actor->id, 'club_id' => $group->value, 'school_id' => $id,
        ], new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'school', 'id' => $id, 'purpose' => 'club_membership_reader.is_active_member',
        ]));
        $facts = $reply->data['result'] ?? [];

        return $reply->ok() && ! $reply->pending() && ($facts['belongs_to_school'] ?? false) === true
            && ($facts['active_member'] ?? false) === true;
    }
}
