<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Drivers;

use LogicException;
use Messenger\Application\Ports\Platform\ErasurePortResult;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerHistoryResult;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\MessengerPort;
use Messenger\Infrastructure\Chatom\ChatomMessengerDriver;
use Messenger\Infrastructure\Composition\FakeDriverGuard;
use Messenger\Infrastructure\Composition\OwnerAdmission;

final readonly class MessengerDriverManager implements MessengerPort
{
    public function __construct(
        private FakeMessengerDriver|false|null $fake = null,
        private ChatomMessengerDriver|false|null $chatom = null,
    ) {}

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
        return $this->resolve()->createChannel(
            kind: $kind,
            schoolId: $schoolId,
            memberUserIds: $memberUserIds,
            title: $title,
            classId: $classId,
            classSubjectId: $classSubjectId,
            clubId: $clubId,
        );
    }

    public function direct(string $firstUserId, string $secondUserId, ?string $schoolId = null): MessengerChannelRef
    {
        return $this->resolve()->direct(firstUserId: $firstUserId, secondUserId: $secondUserId, schoolId: $schoolId);
    }

    public function addMember(MessengerChannelRef $channelRef, string $userId, string $role = 'member'): void
    {
        $this->resolve()->addMember(channelRef: $channelRef, userId: $userId, role: $role);
    }

    public function removeMember(MessengerChannelRef $channelRef, string $userId): void
    {
        $this->resolve()->removeMember(channelRef: $channelRef, userId: $userId);
    }

    public function send(
        MessengerChannelRef $channelRef,
        string $senderId,
        ?string $body = null,
        ?array $attachments = null,
        ?string $clientMessageId = null,
    ): MessengerMessageRef {
        return $this->resolve()->send(
            channelRef: $channelRef,
            senderId: $senderId,
            body: $body,
            attachments: $attachments,
            clientMessageId: $clientMessageId,
        );
    }

    public function delete(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $scope): void
    {
        $this->resolve()->delete(channelRef: $channelRef, messageRef: $messageRef, scope: $scope);
    }

    public function hide(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $moderatorUserId): void
    {
        $this->resolve()->hide(channelRef: $channelRef, messageRef: $messageRef, moderatorUserId: $moderatorUserId);
    }

    public function history(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        return $this->resolve()->history(channelRef: $channelRef, cursor: $cursor, limit: $limit);
    }

    public function reviewHistory(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        return $this->resolve()->reviewHistory(channelRef: $channelRef, cursor: $cursor, limit: $limit);
    }

    public function erase(string $subjectUserId, ?string $requestId = null, string $scopeKind = 'all_spaces'): ErasurePortResult
    {
        OwnerAdmission::require('community.infrastructure.drivers.messengerdrivermanager.erase');
        $driver = config(key: 'messenger.driver');
        $driverName = is_string($driver) ? $driver : '';
        if ($driverName === '') {
            return new ErasurePortResult(
                implemented: false,
                success: false,
                failureReason: 'driver_not_configured',
            );
        }

        return $this->resolve()->erase(subjectUserId: $subjectUserId, requestId: $requestId, scopeKind: $scopeKind);
    }

    private function resolve(): MessengerPort
    {
        $driver = config(key: 'messenger.driver');
        $driverName = is_string($driver) ? $driver : '';

        if ($driverName === 'fake') {
            FakeDriverGuard::assertAllowed();
        }

        return match ($driverName) {
            'fake' => OwnerAdmission::resolve($this->fake, FakeMessengerDriver::class),
            'chatom' => OwnerAdmission::resolve($this->chatom, ChatomMessengerDriver::class),
            '' => throw new LogicException('Messenger driver is not configured.'),
            default => throw new LogicException("Messenger driver [{$driverName}] is not registered."),
        };
    }
}
