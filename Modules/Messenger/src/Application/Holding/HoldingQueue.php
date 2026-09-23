<?php

declare(strict_types=1);

namespace Messenger\Application\Holding;

use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Enums\HeldMessageVerdict;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Infrastructure\Persistence\HeldMessageStoreRepository;
use Platform\Contracts\SettingsPort;

final readonly class HoldingQueue
{
    public function __construct(private HeldMessageStoreRepository $store, private SettingsPort $settings) {}

    /**
     * @param  array<int, array<string, mixed>>|null  $attachments
     */
    public function enqueueHardBlock(
        string $channelRef,
        string $senderId,
        ?string $body = null,
        ?array $attachments = null,
        ?string $clientMessageId = null,
        ?string $schoolId = null,
    ): HeldMessage {
        return $this->store->createHeldWithReport(
            channelRef: $channelRef,
            senderId: $senderId,
            verdict: HeldMessageVerdict::HardBlock,
            status: HeldMessageStatus::Blocked,
            body: $body,
            attachments: $attachments,
            clientMessageId: $clientMessageId,
            schoolId: $schoolId,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $attachments
     */
    public function enqueueForHumanReview(
        string $channelRef,
        string $senderId,
        ?string $body = null,
        ?array $attachments = null,
        ?string $clientMessageId = null,
        ?string $schoolId = null,
    ): ?HeldMessage {
        $hideContent = (bool) $this->settings->resolve(key: 'msg.pending_review_hides_content', scopeIds: []);

        if (! $hideContent) {
            return null;
        }

        return $this->store->createHeldWithReport(
            channelRef: $channelRef,
            senderId: $senderId,
            verdict: HeldMessageVerdict::QueueToHuman,
            status: HeldMessageStatus::Held,
            body: $body,
            attachments: $attachments,
            clientMessageId: $clientMessageId,
            schoolId: $schoolId,
        );
    }
}
