<?php

declare(strict_types=1);

namespace Messenger\Application\Holding;

use Messenger\Application\Gate\MessengerGate;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Infrastructure\Persistence\HeldMessageStoreRepository;
use Platform\Domain\Models\ModelSnapshot;

final readonly class ReleaseHeldMessage
{
    public function __construct(private MessengerGate $gate, private HeldMessageStoreRepository $store) {}

    public function execute(HeldMessage $held): HeldMessage
    {
        $messageRef = $this->gate->send(
            channelRef: new MessengerChannelRef(ref: $held->chatom_channel_ref),
            senderId: $held->sender_id,
            body: $held->body,
            attachments: $this->attachments($held->attachments),
            clientMessageId: $held->client_message_id,
        );

        return $this->store->markReleased(held: $held, releasedMessageRef: $messageRef->ref);
    }

    /**
     * @param  array<string, mixed>|null  $attachments
     * @return list<array<string, mixed>>|null
     */
    private function attachments(?array $attachments): ?array
    {
        if ($attachments === null) {
            return null;
        }

        $normalized = [];
        foreach ($attachments as $attachment) {
            if (! is_array($attachment)) {
                throw new \InvalidArgumentException('Held message attachments must be arrays.');
            }
            $normalized[] = ModelSnapshot::assertStringKeys($attachment);
        }

        return $normalized;
    }
}
