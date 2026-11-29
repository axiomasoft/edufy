<?php

declare(strict_types=1);

namespace Edufy\Wire;

use RuntimeException;

/** Thrown by an owner handler to answer with a catalogued error; details are JSON pointers + reason codes only (no secrets/PII). */
final class WireException extends RuntimeException
{
    /** @param list<array{pointer?: string, reason: string}> $details */
    public function __construct(
        public readonly ErrorCode $error,
        public readonly array $details = [],
        public readonly ?Outcome $outcome = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        if ($error->clientOnly()) {
            throw new \InvalidArgumentException("{$error->value} is client-only and cannot be answered by an owner");
        }
        parent::__construct('wire error: '.$error->value);
    }
}
