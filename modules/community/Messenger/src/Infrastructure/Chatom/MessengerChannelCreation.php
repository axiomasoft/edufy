<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Channels\Data\ChannelView;
use Closure;
use LogicException;
use Messenger\Domain\Models\ChannelMeta;

/** One synchronous native create call. No grant cache, deferred work or adoption of unrelated channels. */
final class MessengerChannelCreation
{
    /** @var (Closure(ChannelSnapshot, ActorRef): ChannelMeta)|null */
    private ?Closure $provision = null;

    private ?string $captured = null;

    public function pending(): bool
    {
        return $this->provision !== null;
    }

    /**
     * @param  Closure(ChannelSnapshot, ActorRef): ChannelMeta  $provision
     * @param  Closure(): ChannelView  $create
     */
    public function run(Closure $provision, Closure $create): ChannelView
    {
        if ($this->provision !== null || $this->captured !== null) {
            throw new LogicException('MESSENGER_CHANNEL_CREATION_REENTRANT');
        }
        $this->provision = $provision;

        try {
            $channel = $create();

            if ($this->captured !== $channel->id->value) {
                throw new LogicException('MESSENGER_CHANNEL_CREATION_NOT_CAPTURED');
            }

            return $channel;
        } finally {
            $this->provision = null;
            $this->captured = null;
        }
    }

    public function capture(ChannelSnapshot $channel, ActorRef $creator): ?ChannelMeta
    {
        if ($this->provision === null) {
            return null;
        }
        $provision = $this->provision;
        $this->provision = null;
        $this->captured = $channel->id->value;

        return $provision($channel, $creator);
    }
}
