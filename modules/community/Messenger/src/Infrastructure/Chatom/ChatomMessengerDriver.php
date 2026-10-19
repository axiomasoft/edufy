<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Platform\ErasurePortResult;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerHistoryResult;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\MessengerPort;

/**
 * Fail-closed placeholder of the Chatom driver (MESSENGER_DRIVER=chatom).
 *
 * The previous adapter (driver, attachment mapper, panel, channel/message policies, prescreen and moderation pipes;
 * see Git history before A2.5) was written against the pre-rewrite Chatom API (Chatom\Data\*, Chatom\Models\*,
 * Chatom\Pipeline\*, Chatom\Panels\*), which the pinned Chatom (8d6b2ac0) no longer has. Per the owner rule
 * "pinned packages at latest HEAD, owning services adapt", community must adapt the driver against the new API
 * before it is available; until then every call fails closed before any SQL/IO and erasure reports "not implemented".
 */
final class ChatomMessengerDriver implements MessengerPort
{
    private const UNAVAILABLE_REASON = 'unavailable:community.realtime.messenger_driver';

    /**
     * @param  list<string>  $memberUserIds
     */
    public function createChannel(
        ChannelKind $kind,
        ?string $schoolId,
        array $memberUserIds,
        ?string $title = null,
        ?string $classId = null,
        ?string $classSubjectId = null,
        ?string $clubId = null,
    ): MessengerChannelRef {
        throw $this->unavailable('create_channel');
    }

    public function direct(string $firstUserId, string $secondUserId, ?string $schoolId = null): MessengerChannelRef
    {
        throw $this->unavailable('direct');
    }

    public function addMember(MessengerChannelRef $channelRef, string $userId, string $role = 'member'): void
    {
        throw $this->unavailable('add_member');
    }

    public function removeMember(MessengerChannelRef $channelRef, string $userId): void
    {
        throw $this->unavailable('remove_member');
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $attachments
     */
    public function send(
        MessengerChannelRef $channelRef,
        string $senderId,
        ?string $body = null,
        ?array $attachments = null,
        ?string $clientMessageId = null,
    ): MessengerMessageRef {
        throw $this->unavailable('send');
    }

    public function delete(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $scope): void
    {
        throw $this->unavailable('delete');
    }

    public function hide(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $moderatorUserId): void
    {
        throw $this->unavailable('hide');
    }

    public function history(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        throw $this->unavailable('history');
    }

    public function reviewHistory(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        throw $this->unavailable('review_history');
    }

    public function erase(string $subjectUserId): ErasurePortResult
    {
        return new ErasurePortResult(implemented: false, success: false, failureReason: 'chatom_adapter_'.self::UNAVAILABLE_REASON);
    }

    private function unavailable(string $method): CapabilityUnavailable
    {
        return new CapabilityUnavailable('community.chatom.messenger_driver.'.$method, 'community', self::UNAVAILABLE_REASON);
    }
}
