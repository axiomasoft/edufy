<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Drivers;

use Illuminate\Support\Str;
use Messenger\Application\Ports\Platform\ErasurePortResult;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerHistoryResult;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\MessengerPort;
use Messenger\Infrastructure\Composition\FakeDriverGuard;
use Messenger\Infrastructure\Composition\OwnerAdmission;

final class FakeMessengerDriver implements MessengerPort
{
    /** @var array<string, array{kind: ChannelKind, members: list<string>}> */
    private array $channels = [];

    /** @var array<string, list<array{ref: string, sender_id: string, body: ?string, deleted?: bool}>> */
    private array $messages = [];

    public int $sendCallCount = 0;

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
        FakeDriverGuard::assertAllowed();
        unset($schoolId, $title, $classId, $classSubjectId, $clubId);

        $ref = (string) Str::uuid7();
        $this->channels[$ref] = ['kind' => $kind, 'members' => array_values(array_unique($memberUserIds))];

        return new MessengerChannelRef(ref: $ref);
    }

    public function direct(string $firstUserId, string $secondUserId, ?string $schoolId = null): MessengerChannelRef
    {
        FakeDriverGuard::assertAllowed();
        unset($schoolId);

        return $this->createChannel(
            kind: ChannelKind::Direct,
            schoolId: null,
            memberUserIds: [$firstUserId, $secondUserId],
        );
    }

    public function addMember(MessengerChannelRef $channelRef, string $userId, string $role = 'member'): void
    {
        FakeDriverGuard::assertAllowed();
        unset($role);

        if (! isset($this->channels[$channelRef->ref])) {
            throw new \InvalidArgumentException('Unknown fake messenger channel.');
        }
        $this->channels[$channelRef->ref]['members'][] = $userId;
        $this->channels[$channelRef->ref]['members'] = array_values(array_unique($this->channels[$channelRef->ref]['members']));
    }

    public function removeMember(MessengerChannelRef $channelRef, string $userId): void
    {
        FakeDriverGuard::assertAllowed();
        $this->channels[$channelRef->ref]['members'] = array_values(array_filter(
            $this->channels[$channelRef->ref]['members'],
            static fn (string $memberId): bool => $memberId !== $userId,
        ));
    }

    public function send(
        MessengerChannelRef $channelRef,
        string $senderId,
        ?string $body = null,
        ?array $attachments = null,
        ?string $clientMessageId = null,
    ): MessengerMessageRef {
        FakeDriverGuard::assertAllowed();
        unset($attachments, $clientMessageId);

        $this->sendCallCount++;
        $ref = (string) Str::uuid7();
        $this->messages[$channelRef->ref][] = [
            'ref' => $ref,
            'sender_id' => $senderId,
            'body' => $body,
        ];

        return new MessengerMessageRef(ref: $ref);
    }

    public function delete(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $scope): void
    {
        FakeDriverGuard::assertAllowed();
        unset($channelRef, $messageRef, $scope);
    }

    public function hide(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $moderatorUserId): void
    {
        FakeDriverGuard::assertAllowed();
        unset($moderatorUserId);

        foreach ($this->messages[$channelRef->ref] ?? [] as $index => $message) {
            if ($message['ref'] !== $messageRef->ref) {
                continue;
            }

            $this->messages[$channelRef->ref][$index] = [
                'ref' => $message['ref'],
                'sender_id' => $message['sender_id'],
                'body' => $message['body'],
                'deleted' => true,
            ];

            return;
        }

        throw new \InvalidArgumentException('Unknown fake messenger message.');
    }

    public function history(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        FakeDriverGuard::assertAllowed();
        unset($cursor);

        $visible = array_values(array_filter(
            $this->messages[$channelRef->ref] ?? [],
            static fn (array $message): bool => ! ($message['deleted'] ?? false),
        ));

        return new MessengerHistoryResult(messages: array_slice($visible, 0, $limit));
    }

    public function reviewHistory(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        FakeDriverGuard::assertAllowed();
        unset($cursor);

        $messages = [];
        foreach (array_slice($this->messages[$channelRef->ref] ?? [], 0, $limit) as $message) {
            $messages[] = [
                'ref' => $message['ref'],
                'sender_id' => $message['sender_id'],
                'body' => $message['body'],
                'deleted' => (bool) ($message['deleted'] ?? false),
            ];
        }

        return new MessengerHistoryResult(messages: $messages);
    }

    public function erase(string $subjectUserId, ?string $requestId = null, string $scopeKind = 'all_spaces'): ErasurePortResult
    {
        FakeDriverGuard::assertAllowed();
        OwnerAdmission::require('community.infrastructure.drivers.fakemessengerdriver.erase');
        unset($subjectUserId, $requestId, $scopeKind);

        return new ErasurePortResult(
            implemented: false,
            success: false,
            failureReason: 'FakeMessengerDriver does not implement package content erasure.',
        );
    }
}
