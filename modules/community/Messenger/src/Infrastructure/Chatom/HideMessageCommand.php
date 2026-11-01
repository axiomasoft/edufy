<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;

final readonly class HideMessageCommand
{
    public function __construct(public ChannelId $channel, public MessageId $message, public int $revision, public ActorRef $actor) {}
}
