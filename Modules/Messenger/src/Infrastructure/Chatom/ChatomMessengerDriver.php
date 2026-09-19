<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Data\Attachments\AttachmentData;
use Chatom\Data\Channels\CreateChannelData;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Messages\DeleteScope;
use Chatom\Facades\Chatom;
use Chatom\Http\UserResolution\IdChatable;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Identity\Domain\Models\User;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerHistoryResult;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Enums\ChannelKind;
use Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository;
use Platform\Contracts\ErasurePortResult;

final readonly class ChatomMessengerDriver implements MessengerPort
{
    public const PANEL = 'school_messenger';

    public function __construct(private ChannelMetaStoreRepository $channelMeta) {}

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
        $createdBy = $memberUserIds[0] ?? throw new \InvalidArgumentException('createChannel requires at least one member.');

        $channel = Chatom::channels()->create(data: new CreateChannelData(
            type: $this->mapKindToType(kind: $kind),
            createdBy: $createdBy,
            panel: self::PANEL,
            title: $title,
            memberIds: $memberUserIds,
        ));

        $this->channelMeta->create(
            chatomChannelRef: (string) $channel->getKey(),
            kind: $kind,
            schoolId: $schoolId,
            classId: $classId,
            classSubjectId: $classSubjectId,
            clubId: $clubId,
            provisionedBy: $createdBy,
        );

        return new MessengerChannelRef(ref: (string) $channel->getKey());
    }

    public function direct(string $firstUserId, string $secondUserId, ?string $schoolId = null): MessengerChannelRef
    {
        $first = $this->resolveUser(userId: $firstUserId);
        $second = $this->resolveUser(userId: $secondUserId);

        $channel = Chatom::channels()->direct(a: $first, b: $second, panel: self::PANEL);

        if ($this->channelMeta->findByChatomRef(chatomChannelRef: (string) $channel->getKey()) === null) {
            $this->channelMeta->create(
                chatomChannelRef: (string) $channel->getKey(),
                kind: ChannelKind::Direct,
                schoolId: $schoolId,
                provisionedBy: $firstUserId,
            );
        }

        return new MessengerChannelRef(ref: (string) $channel->getKey());
    }

    public function addMember(MessengerChannelRef $channelRef, string $userId, string $role = 'member'): void
    {
        unset($role);

        $channel = $this->findChannel(channelRef: $channelRef);

        Chatom::channels()->addMember(
            channel: $channel,
            actor: new IdChatable(id: $userId),
        );
    }

    public function removeMember(MessengerChannelRef $channelRef, string $userId): void
    {
        $channel = $this->findChannel(channelRef: $channelRef);

        Chatom::channels()->removeMember(
            channel: $channel,
            actor: new IdChatable(id: $userId),
        );
    }

    public function send(
        MessengerChannelRef $channelRef,
        string $senderId,
        ?string $body = null,
        ?array $attachments = null,
        ?string $clientMessageId = null,
    ): MessengerMessageRef {
        $sender = $this->resolveUser(userId: $senderId);

        $message = Chatom::messages()->send(data: new SendMessageData(
            channelId: $channelRef->ref,
            sender: $sender,
            body: $body ?? '',
            panel: self::PANEL,
            attachments: $this->mapAttachments(attachments: $attachments),
            clientMessageId: $clientMessageId,
        ));

        return new MessengerMessageRef(ref: (string) $message->getKey());
    }

    public function delete(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $scope): void
    {
        $channel = $this->findChannel(channelRef: $channelRef);
        $message = $this->findMessage(channel: $channel, messageRef: $messageRef);
        $actor = $this->resolveUser(userId: (string) $message->getAttribute(key: 'sender_id'));

        Chatom::messages()->delete(
            message: $message,
            actor: $actor,
            scope: $scope === 'everyone' ? DeleteScope::Everyone : DeleteScope::SelfOnly,
        );
    }

    public function history(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        $channel = $this->findChannel(channelRef: $channelRef);
        $paginator = Chatom::messages()->history(channel: $channel, cursor: $cursor, limit: $limit);

        $messages = [];

        /** @var Message $message */
        foreach ($paginator->items() as $message) {
            $messages[] = [
                'ref' => (string) $message->getKey(),
                'sender_id' => (string) $message->getAttribute(key: 'sender_id'),
                'body' => $message->getAttribute(key: 'body'),
            ];
        }

        return new MessengerHistoryResult(messages: $messages);
    }

    public function erase(string $subjectUserId): ErasurePortResult
    {
        unset($subjectUserId);

        return new ErasurePortResult(
            implemented: false,
            success: false,
            failureReason: 'ChatomMessengerDriver package content erasure is not implemented.',
        );
    }

    private function resolveUser(string $userId): User
    {
        return User::query()->findOrFail(id: $userId);
    }

    private function findChannel(MessengerChannelRef $channelRef): Channel
    {
        $channel = Chatom::channels()->find(id: $channelRef->ref, panel: self::PANEL);

        if (! $channel instanceof Channel) {
            throw new \InvalidArgumentException("Unknown chatom channel [{$channelRef->ref}].");
        }

        return $channel;
    }

    private function findMessage(Channel $channel, MessengerMessageRef $messageRef): Message
    {
        $paginator = Chatom::messages()->history(channel: $channel, limit: 100);

        /** @var Message $message */
        foreach ($paginator->items() as $message) {
            if ((string) $message->getKey() === $messageRef->ref) {
                return $message;
            }
        }

        throw new \InvalidArgumentException("Unknown chatom message [{$messageRef->ref}].");
    }

    private function mapKindToType(ChannelKind $kind): string
    {
        return match ($kind) {
            ChannelKind::Direct => 'direct',
            ChannelKind::Announcement => 'edufy_announcement',
            default => 'edufy_group',
        };
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $attachments
     * @return array<int, AttachmentData>
     */
    private function mapAttachments(?array $attachments): array
    {
        unset($attachments);

        return [];
    }
}
