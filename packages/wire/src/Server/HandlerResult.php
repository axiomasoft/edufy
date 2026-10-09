<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

use InvalidArgumentException;

/** Owner handler answer: done (effect committed, HTTP 200) or pending (accepted durable intent, HTTP 202). */
final readonly class HandlerResult
{
    /** @param array<string, mixed> $data */
    public function __construct(public array $data, public string $status = 'done', public ?int $revision = null)
    {
        if (! in_array($status, ['done', 'pending'], true)) {
            throw new InvalidArgumentException('status must be done or pending');
        }
    }
}
