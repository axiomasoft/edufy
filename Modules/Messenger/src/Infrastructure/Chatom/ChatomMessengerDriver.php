<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Contracts\Chatable;
use Chatom\Data\Channels\CreateChannelData;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Messages\DeleteScope;
use Chatom\Facades\Chatom;
use Chatom\Http\UserResolution\IdChatable;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerHistoryResult;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\MessengerPort;
use Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository;
use Platform\Contracts\ErasurePortResult;
use Platform\Domain\Models\ModelSnapshot;

final readonly class ChatomMessengerDriver implements MessengerPort
{
    public const PANEL = 'school_messenger';

    public function __construct(
        private ChannelMetaStoreRepository|false|null $channelMeta = null,
        private HostChatomAttachmentMapper|false|null $attachmentMapper = null,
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
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.chatommessengerdriver.createChannel');
        $createdBy = $memberUserIds[0] ?? throw new \InvalidArgumentException('createChannel requires at least one member.');

        $channel = Chatom::channels()->create(data: new CreateChannelData(
            type: HostChatomChannelTypeMapper::chatomTypeFor(kind: $kind),
            createdBy: $createdBy,
            panel: self::PANEL,
            title: $title,
            memberIds: $memberUserIds,
        ));

        \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->channelMeta, \Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository::class)->create(
            chatomChannelRef: ModelSnapshot::scalarKeyString(model: $channel),
            kind: $kind,
            schoolId: $schoolId,
            classId: $classId,
            classSubjectId: $classSubjectId,
            clubId: $clubId,
            provisionedBy: $createdBy,
        );

        return new MessengerChannelRef(ref: ModelSnapshot::scalarKeyString(model: $channel));
    }

    public function direct(string $firstUserId, string $secondUserId, ?string $schoolId = null): MessengerChannelRef
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.chatommessengerdriver.direct');
        $first = $this->resolveChatable(userId: $firstUserId);
        $second = $this->resolveChatable(userId: $secondUserId);

        $channel = Chatom::channels()->direct(a: $first, b: $second, panel: self::PANEL);
        $channelRef = ModelSnapshot::scalarKeyString(model: $channel);

        if (\Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->channelMeta, \Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository::class)->findByChatomRef(chatomChannelRef: $channelRef) === null) {
            \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->channelMeta, \Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository::class)->create(
                chatomChannelRef: $channelRef,
                kind: ChannelKind::Direct,
                schoolId: $schoolId,
                provisionedBy: $firstUserId,
            );
        }

        return new MessengerChannelRef(ref: $channelRef);
    }

    public function addMember(MessengerChannelRef $channelRef, string $userId, string $role = 'member'): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.chatommessengerdriver.addMember');
        unset($role);

        $channel = $this->findChannel(channelRef: $channelRef);

        Chatom::channels()->addMember(
            channel: $channel,
            actor: new IdChatable(id: $userId),
        );
    }

    public function removeMember(MessengerChannelRef $channelRef, string $userId): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.chatommessengerdriver.removeMember');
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
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.chatommessengerdriver.send');
        $sender = $this->resolveChatable(userId: $senderId);

        $message = Chatom::messages()->send(data: new SendMessageData(
            channelId: $channelRef->ref,
            sender: $sender,
            body: $body ?? '',
            panel: self::PANEL,
            attachments: \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->attachmentMapper, \Messenger\Infrastructure\Chatom\HostChatomAttachmentMapper::class)->toAttachmentDataList(attachments: $attachments),
            clientMessageId: $clientMessageId,
        ));

        return new MessengerMessageRef(ref: ModelSnapshot::scalarKeyString(model: $message));
    }

    public function delete(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $scope): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.chatommessengerdriver.delete');
        $channel = $this->findChannel(channelRef: $channelRef);
        $message = $this->findMessage(channel: $channel, messageRef: $messageRef);
        $senderId = $message->getAttribute(key: 'sender_id');
        if (! is_string($senderId)) {
            throw new \InvalidArgumentException('Message sender_id must be a string.');
        }
        $actor = $this->resolveChatable(userId: $senderId);

        Chatom::messages()->delete(
            message: $message,
            actor: $actor,
            scope: $scope === 'everyone' ? DeleteScope::Everyone : DeleteScope::SelfOnly,
        );
    }

    public function hide(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $moderatorUserId): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.chatommessengerdriver.hide');
        $channel = $this->findChannel(channelRef: $channelRef);
        $message = $this->findMessage(channel: $channel, messageRef: $messageRef);
        $actor = $this->resolveChatable(userId: $moderatorUserId);

        Chatom::messages()->delete(
            message: $message,
            actor: $actor,
            scope: DeleteScope::Everyone,
        );
    }

    public function history(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.chatommessengerdriver.history');
        $channel = $this->findChannel(channelRef: $channelRef);
        $paginator = Chatom::messages()->history(channel: $channel, cursor: $cursor, limit: $limit);

        $messages = [];

        /** @var Message $message */
        foreach ($paginator->items() as $message) {
            $messages[] = $this->mapHistoryMessage(message: $message, includeDeleted: false);
        }

        return new MessengerHistoryResult(messages: $messages);
    }

    public function reviewHistory(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.chatommessengerdriver.reviewHistory');
        unset($cursor);

        $channel = $this->findChannel(channelRef: $channelRef);
        $query = Message::query()
            ->withTrashed()
            ->with(relations: 'attachments')
            ->where(column: 'channel_id', operator: '=', value: $channel->getKey())
            ->latest('created_at')
            ->orderByDesc((new Message)->getKeyName())
            ->limit($limit);

        $messages = [];

        /** @var Message $message */
        foreach ($query->get() as $message) {
            $messages[] = $this->mapHistoryMessage(message: $message, includeDeleted: true);
        }

        return new MessengerHistoryResult(messages: $messages);
    }

    public function erase(string $subjectUserId): ErasurePortResult
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.chatommessengerdriver.erase');
        unset($subjectUserId);

        return new ErasurePortResult(
            implemented: false,
            success: false,
            failureReason: 'ChatomMessengerDriver package content erasure is not implemented.',
        );
    }

    private function resolveChatable(string $userId): Chatable
    {
        return new IdChatable(id: $userId);
    }

    private function findChannel(MessengerChannelRef $channelRef): Channel
    {
        $channel = Chatom::channels()->find(id: $channelRef->ref, panel: self::PANEL);

        if (! $channel instanceof Channel) {
            throw new \InvalidArgumentException("Unknown chatom channel [{$channelRef->ref}].");
        }

        return $channel;
    }

    /**
     * @return array{
     *     ref: string,
     *     sender_id: string,
     *     body: ?string,
     *     attachments: list<array{type: string, url: string, size_bytes: int, name: ?string, meta: array<string, mixed>}>|null,
     *     deleted?: bool
     * }
     */
    private function mapHistoryMessage(Message $message, bool $includeDeleted): array
    {
        $hostAttachments = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->attachmentMapper, \Messenger\Infrastructure\Chatom\HostChatomAttachmentMapper::class)->fromMessage(message: $message);
        $body = $message->getAttribute(key: 'body');

        $mapped = [
            'ref' => ModelSnapshot::scalarKeyString(model: $message),
            'sender_id' => $this->stringAttribute(model: $message, key: 'sender_id'),
            'body' => is_string($body) ? $body : null,
            'attachments' => $hostAttachments === [] ? null : $hostAttachments,
        ];

        if ($includeDeleted) {
            $mapped['deleted'] = $message->trashed();
        }

        return $mapped;
    }

    private function findMessage(Channel $channel, MessengerMessageRef $messageRef): Message
    {
        $message = Message::query()
            ->where(column: 'channel_id', operator: '=', value: $channel->getKey())
            ->find($messageRef->ref);

        if (! $message instanceof Message) {
            throw new \InvalidArgumentException("Unknown chatom message [{$messageRef->ref}].");
        }

        return $message;
    }

    private function stringAttribute(Message $model, string $key): string
    {
        $value = $model->getAttribute($key);
        if (! is_string($value)) {
            throw new \InvalidArgumentException("Attribute [{$key}] must be a string.");
        }

        return $value;
    }
}
