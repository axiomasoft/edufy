<?php

declare(strict_types=1);

namespace Messenger\Contracts;

final readonly class MessengerHistoryResult
{
    /**
     * @param  list<array{
     *     ref: string,
     *     sender_id: string,
     *     body: ?string,
     *     attachments?: list<array{file_id: string}|array{type: string, url: string, size_bytes: int, name: ?string, meta: array<string, mixed>}>|null,
     *     deleted?: bool,
     *     moderation_hidden?: bool,
     *     position?: int,
     *     revision?: int
     * }>  $messages
     */
    public function __construct(public array $messages, public ?string $nextCursor = null) {}
}
