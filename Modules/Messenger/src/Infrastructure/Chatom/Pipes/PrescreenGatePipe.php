<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom\Pipes;

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Closure;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Holding\HoldingQueue;
use Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository;
use Moderation\Contracts\PrescreenGate;

final readonly class PrescreenGatePipe implements MessagePipe
{
    public function __construct(
        private PrescreenGate $prescreen,
        private HoldingQueue $holdingQueue,
        private ChannelMetaStoreRepository $channelMeta,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        $meta = $this->channelMeta->findByChatomRef(chatomChannelRef: $data->channelId);
        $schoolId = $meta?->school_id;

        $result = $this->prescreen->screen(request: [
            'body' => $data->body,
            'school_id' => $schoolId,
            'age_band' => '13_plus',
            'surface' => 'messenger',
            'actor_id' => (string) $data->sender->getChatomId(),
            'channel_ref' => $data->channelId,
        ]);

        return match ($result['state'] ?? '') {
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

        $meta = $this->channelMeta->findByChatomRef(chatomChannelRef: $data->channelId);

        DB::afterRollBack(callback: function () use ($data, $meta): void {
            $this->holdingQueue->enqueueHardBlock(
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

        $meta = $this->channelMeta->findByChatomRef(chatomChannelRef: $data->channelId);

        DB::afterRollBack(callback: function () use ($data, $meta): void {
            $this->holdingQueue->enqueueForHumanReview(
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
            callback: static fn ($attachment): array => is_array($attachment) ? $attachment : [],
            array: $data->attachments,
        );
    }
}
