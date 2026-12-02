<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Transcript;

use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Models\ChannelMeta;

interface AuthenticatedChannelAccess
{
    public function accountId(): string;

    public function channel(MessengerChannelRef $reference): ChannelMeta;
}
