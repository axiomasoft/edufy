<?php

declare(strict_types=1);

namespace Edufy\Runtime;

use RuntimeException;

/** An operation whose owner implementation/protocol is not available in this service. Rendered as HTTP 503. */
final class CapabilityUnavailable extends RuntimeException
{
    public function __construct(public readonly string $operation, public readonly string $owner, public readonly string $reason)
    {
        parent::__construct('Capability unavailable: '.$operation.' ('.$reason.').');
    }

    /** @return array{error: array{code: string, operation: string, owner: string, reason: string}} */
    public function envelope(): array
    {
        return ['error' => ['code' => 'capability_unavailable', 'operation' => $this->operation, 'owner' => $this->owner, 'reason' => $this->reason]];
    }
}
