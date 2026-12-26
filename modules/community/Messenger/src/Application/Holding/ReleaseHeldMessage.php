<?php

declare(strict_types=1);

namespace Messenger\Application\Holding;

use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use InvalidArgumentException;
use Messenger\Application\Gate\MessengerGate;
use Messenger\Application\Ports\Holding\HeldMessagePublisher;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Infrastructure\Persistence\HeldMessageStoreRepository;

/** The input model supplies an identity only; publication reloads the owning immutable proposal. */
final readonly class ReleaseHeldMessage
{
    public function __construct(private MessengerGate|false|null $gate = null, private HeldMessageStoreRepository|false|null $store = null) {}

    public function execute(HeldMessage $held): HeldMessage
    {
        if (config('messenger.driver') === 'chatom') {
            return app(HeldMessagePublisher::class)->releaseHeld($held->id);
        }
        // Preserve the existing test-driver composition; production fake effects remain forbidden by its driver.
        $message = RuntimeOwnerAdmission::resolveCollaborator($this->gate, MessengerGate::class)->send(
            channelRef: new MessengerChannelRef($held->chatom_channel_ref), senderId: $held->sender_id,
            body: $held->body, attachments: $this->attachments($held->attachments), clientMessageId: $held->client_message_id,
        );

        return RuntimeOwnerAdmission::resolveCollaborator($this->store, HeldMessageStoreRepository::class)->markReleased(held: $held, releasedMessageRef: $message->ref);
    }

    /** @param array<string, mixed>|null $attachments
     * @return list<array<string, mixed>>|null */
    private function attachments(?array $attachments): ?array
    {
        if ($attachments === null) {
            return null;
        }
        $normalized = [];
        foreach ($attachments as $attachment) {
            if (! is_array($attachment)) {
                throw new InvalidArgumentException('Held message attachments must be arrays.');
            }
            $normalized[] = ModelSnapshot::assertStringKeys($attachment);
        }

        return $normalized;
    }
}
