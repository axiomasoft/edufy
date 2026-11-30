<?php

declare(strict_types=1);

namespace Messenger\Contracts;

use Messenger\Application\Ports\Platform\ErasurePortResult;

interface MessengerPort
{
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
    ): MessengerChannelRef;

    public function direct(string $firstUserId, string $secondUserId, ?string $schoolId = null): MessengerChannelRef;

    public function addMember(MessengerChannelRef $channelRef, string $userId, string $role = 'member'): void;

    public function removeMember(MessengerChannelRef $channelRef, string $userId): void;

    /**
     * @param  array<int, array<string, mixed>>|null  $attachments
     */
    public function send(
        MessengerChannelRef $channelRef,
        string $senderId,
        ?string $body = null,
        ?array $attachments = null,
        ?string $clientMessageId = null,
    ): MessengerMessageRef;

    public function delete(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $scope): void;

    public function hide(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $moderatorUserId): void;

    public function history(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult;

    public function reviewHistory(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult;

    public function erase(string $subjectUserId, ?string $requestId = null, string $scopeKind = 'all_spaces'): ErasurePortResult;
}
