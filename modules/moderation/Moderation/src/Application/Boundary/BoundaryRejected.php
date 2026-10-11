<?php

declare(strict_types=1);

namespace Moderation\Application\Boundary;

use RuntimeException;

/**
 * C5.1: a named refusal of the moderation boundary. The presentation layer maps the reason onto the wire error code;
 * the application layer stays free of transport types.
 */
final class BoundaryRejected extends RuntimeException
{
    public const INVALID = 'invalid';

    public const FORBIDDEN = 'forbidden';

    public const UNAUTHENTICATED = 'unauthenticated';

    public const NOT_FOUND = 'not_found';

    public const CONFLICT = 'conflict';

    public const STALE = 'stale_revision';

    public function __construct(public readonly string $reason, public readonly string $pointer = '', string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }
}
