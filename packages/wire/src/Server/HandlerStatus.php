<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

/** Owner handler completion status (matches contracts/_shared/success.schema.json). */
enum HandlerStatus: string
{
    case Done = 'done';
    case Pending = 'pending';

    #[\NoDiscard]
    public function httpStatus(): int
    {
        return $this === self::Pending ? 202 : 200;
    }
}
