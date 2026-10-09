<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom\Pipes;

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Closure;
use Identity\Contracts\AgeBand;
use Identity\Contracts\StudentAgeReader;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Holding\HoldingQueue;
use Messenger\Infrastructure\Chatom\HostChatomAttachmentMapper;
use Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository;
use Moderation\Contracts\PrescreenGate;
use Throwable;

final readonly class PrescreenGatePipe implements MessagePipe
{
    public function __construct(
        private PrescreenGate|false|null $prescreen = null,
        private HoldingQueue|false|null $holdingQueue = null,
        private ChannelMetaStoreRepository|false|null $channelMeta = null,
        private StudentAgeReader|false|null $studentAge = null,
        private HostChatomAttachmentMapper|false|null $attachmentMapper = null,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.pipes.prescreengatepipe.handle');
        $meta = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->channelMeta, \Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository::class)->findByChatomRef(chatomChannelRef: $data->channelId);
        $schoolId = $meta?->school_id;

        $result = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->prescreen, \Moderation\Contracts\PrescreenGate::class)->screen(request: [
            'body' => $data->body,
            'school_id' => $schoolId,
            'age_band' => $this->senderAgeBand(data: $data),
            'surface' => 'messenger',
            'actor_id' => (string) $data->sender->getChatomId(),
            'channel_ref' => $data->channelId,
        ]);

        return match ($result['state']) {
            'rejected' => $this->rejectHard(data: $data, result: $result),
            'held' => $this->rejectHeld(data: $data, result: $result),
            default => $next($this->withPublishedBody(data: $data, result: $result)),
        };
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function rejectHard(SendMessageData $data, array $result): never
    {
        unset($result);

        $meta = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->channelMeta, \Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository::class)->findByChatomRef(chatomChannelRef: $data->channelId);

        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.pipes.prescreengatepipe.rejectHard');
        DB::afterRollBack(callback: function () use ($data, $meta): void {
            \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->holdingQueue, \Messenger\Application\Holding\HoldingQueue::class)->enqueueHardBlock(
                channelRef: $data->channelId,
                senderId: (string) $data->sender->getChatomId(),
                body: $data->body,
                attachments: $this->normalizeAttachments(data: $data),
                clientMessageId: $data->clientMessageId,
                schoolId: $meta?->school_id,
            );
        });

        throw new MessageRejectedException(reason: 'prescreen_rejected');
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function rejectHeld(SendMessageData $data, array $result): never
    {
        unset($result);

        $meta = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->channelMeta, \Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository::class)->findByChatomRef(chatomChannelRef: $data->channelId);

        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.pipes.prescreengatepipe.rejectHeld');
        DB::afterRollBack(callback: function () use ($data, $meta): void {
            \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->holdingQueue, \Messenger\Application\Holding\HoldingQueue::class)->enqueueForHumanReview(
                channelRef: $data->channelId,
                senderId: (string) $data->sender->getChatomId(),
                body: $data->body,
                attachments: $this->normalizeAttachments(data: $data),
                clientMessageId: $data->clientMessageId,
                schoolId: $meta?->school_id,
            );
        });

        throw new MessageRejectedException(reason: 'prescreen_held');
    }

    private function senderAgeBand(SendMessageData $data): string
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.chatom.pipes.prescreengatepipe.senderAgeBand');
        try {
            return \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->studentAge, \Identity\Contracts\StudentAgeReader::class)->ageBand(userId: (string) $data->sender->getChatomId())->value;
        } catch (Throwable) {
            return AgeBand::Unknown->value;
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function withPublishedBody(SendMessageData $data, array $result): SendMessageData
    {
        $publishedBody = is_string($result['published_body'] ?? null) && $result['published_body'] !== ''
            ? $result['published_body']
            : $data->body;

        return new SendMessageData(
            channelId: $data->channelId,
            sender: $data->sender,
            body: $publishedBody,
            content: $data->content,
            type: $data->type,
            panel: $data->panel,
            replyToId: $data->replyToId,
            parentId: $data->parentId,
            attachments: $data->attachments,
            extraData: [...$data->extraData, 'edufy_prescreen' => $result],
            clientMessageId: $data->clientMessageId,
            mentions: $data->mentions,
            silent: $data->silent,
        );
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function normalizeAttachments(SendMessageData $data): ?array
    {
        if ($data->attachments === []) {
            return null;
        }

        return array_map(
            callback: fn ($attachment): array => \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->attachmentMapper, \Messenger\Infrastructure\Chatom\HostChatomAttachmentMapper::class)->toHostArray(attachment: $attachment),
            array: $data->attachments,
        );
    }
}
