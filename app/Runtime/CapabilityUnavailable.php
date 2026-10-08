<?php

declare(strict_types=1);

namespace App\Runtime;

use RuntimeException;

final class CapabilityUnavailable extends RuntimeException
{
    public function __construct(public readonly string $operation, public readonly string $owner, public readonly string $reason)
    {
        parent::__construct('Capability unavailable: '.$operation.' ('.$reason.').');
    }

    public function envelope(): array
    {
        return ['error' => ['code' => 'capability_unavailable', 'operation' => $this->operation, 'owner' => $this->owner, 'reason' => $this->reason]];
    }
}
