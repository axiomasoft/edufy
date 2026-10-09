<?php

declare(strict_types=1);

namespace Messenger\Application\Moderation;

use Messenger\Application\Gate\MessengerGate;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerHistoryResult;
use Messenger\Infrastructure\Persistence\ModerationRecordStoreRepository;

final readonly class ReviewHistory
{
    public function __construct(
        private MessengerGate|false|null $gate = null,
        private ModerationRecordStoreRepository|false|null $records = null,
    ) {}

    public function execute(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        $raw = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->gate, \Messenger\Application\Gate\MessengerGate::class)->reviewHistory(channelRef: $channelRef, cursor: $cursor, limit: $limit);
        $hidden = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->records, \Messenger\Infrastructure\Persistence\ModerationRecordStoreRepository::class)->hiddenByMessageRefs(
            chatomMessageRefs: array_map(
                static fn (array $message): string => $message['ref'],
                $raw->messages,
            ),
        );

        $messages = [];

        foreach ($raw->messages as $message) {
            $record = $hidden[$message['ref']] ?? null;
            $deleted = (bool) ($message['deleted'] ?? false);

            if ($deleted && $record === null) {
                $message['body'] = null;
                $message['attachments'] = null;
            }

            $message['moderation_hidden'] = $record !== null;
            $messages[] = $message;
        }

        return new MessengerHistoryResult(messages: $messages);
    }
}
