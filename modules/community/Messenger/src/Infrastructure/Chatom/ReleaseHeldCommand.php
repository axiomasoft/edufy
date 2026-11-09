<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;

/** Trusted owner command; no HTTP deserializer or client-supplied resolution grants authority. */
final readonly class ReleaseHeldCommand
{
    public function __construct(public string $heldId, public ChannelId $channel, public ActorRef $reviewer,
        public string $sourceHash, public ?string $school, public ?ApprovedHeldFiles $files = null,
        public ?string $prescreenId = null) {}
}
