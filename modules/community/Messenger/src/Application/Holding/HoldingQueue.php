<?php

declare(strict_types=1);

namespace Messenger\Application\Holding;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Messenger\Application\Ports\Platform\SettingsPort;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Enums\HeldMessageVerdict;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Infrastructure\Persistence\HeldMessageStoreRepository;

final readonly class HoldingQueue
{
    public function __construct(private HeldMessageStoreRepository|false|null $store = null, private SettingsPort|false|null $settings = null) {}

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
        return RuntimeOwnerAdmission::resolveCollaborator($this->store, HeldMessageStoreRepository::class)->createHeldWithReport(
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
        RuntimeOwnerAdmission::requireFor('community.application.holding.holdingqueue.enqueueForHumanReview', 'community');
        $hideContent = (bool) RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'msg.pending_review_hides_content', scopeIds: []);

        if (! $hideContent) {
            return null;
        }

        return RuntimeOwnerAdmission::resolveCollaborator($this->store, HeldMessageStoreRepository::class)->createHeldWithReport(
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
