<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Drivers;

use Illuminate\Support\Str;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerHistoryResult;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\MessengerPort;
use Platform\Contracts\ErasurePortResult;

final class FakeMessengerDriver implements MessengerPort
{
    /** @var array<string, array{kind: ChannelKind, members: list<string>}> */
    private array $channels = [];

    /** @var array<string, list<array{ref: string, sender_id: string, body: ?string}>> */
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
        unset($schoolId, $title, $classId, $classSubjectId, $clubId);

        $ref = (string) Str::uuid7();
        $this->channels[$ref] = ['kind' => $kind, 'members' => array_values(array_unique($memberUserIds))];

        return new MessengerChannelRef(ref: $ref);
    }

    public function direct(string $firstUserId, string $secondUserId, ?string $schoolId = null): MessengerChannelRef
    {
        unset($schoolId);

        return $this->createChannel(
            kind: ChannelKind::Direct,
            schoolId: null,
            memberUserIds: [$firstUserId, $secondUserId],
        );
    }

    public function addMember(MessengerChannelRef $channelRef, string $userId, string $role = 'member'): void
    {
        unset($role);

        if (! isset($this->channels[$channelRef->ref])) {
            throw new \InvalidArgumentException('Unknown fake messenger channel.');
        }
        $this->channels[$channelRef->ref]['members'][] = $userId;
        $this->channels[$channelRef->ref]['members'] = array_values(array_unique($this->channels[$channelRef->ref]['members']));
    }

    public function removeMember(MessengerChannelRef $channelRef, string $userId): void
    {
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
        unset($channelRef, $messageRef, $scope);
    }

    public function history(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        unset($cursor);

        return new MessengerHistoryResult(messages: array_slice($this->messages[$channelRef->ref] ?? [], 0, $limit));
    }

    public function erase(string $subjectUserId): ErasurePortResult
    {
        unset($subjectUserId);

        return new ErasurePortResult(
            implemented: false,
            success: false,
            failureReason: 'FakeMessengerDriver does not implement package content erasure.',
        );
    }
}
