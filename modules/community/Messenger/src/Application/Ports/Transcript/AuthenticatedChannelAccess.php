<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Transcript;

use Chatom\Actors\Data\ActorRef;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Models\ChannelMeta;

interface AuthenticatedChannelAccess
{
    public function actor(): ActorRef;

    public function channel(MessengerChannelRef $reference): ChannelMeta;
}
