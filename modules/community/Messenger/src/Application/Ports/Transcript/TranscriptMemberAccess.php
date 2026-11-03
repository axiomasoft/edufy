<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Transcript;

use Chatom\Actors\Data\ActorRef;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Models\ChannelMeta;

/** Current authorization for an explicitly installed transcript member integration. */
interface TranscriptMemberAccess
{
    public function allows(ChannelMeta $meta, MessengerChannelRef $channel, ActorRef $viewer, ActorRef $member): bool;
}
