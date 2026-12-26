<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

use InvalidArgumentException;

/** Owner handler answer: done (effect committed, HTTP 200) or pending (accepted durable intent, HTTP 202). */
final readonly class HandlerResult
{
    public string $status;

    public HandlerStatus $statusEnum;

    /** @param array<string, mixed> $data */
    public function __construct(public array $data, HandlerStatus|string $status = HandlerStatus::Done, public ?int $revision = null)
    {
        $resolved = $status instanceof HandlerStatus ? $status : HandlerStatus::tryFrom($status);
        if ($resolved === null) {
            throw new InvalidArgumentException('status must be done or pending');
        }
        $this->statusEnum = $resolved;
        $this->status = $resolved->value;
    }
}
