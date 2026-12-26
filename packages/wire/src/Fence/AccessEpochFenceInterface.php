<?php

declare(strict_types=1);

namespace Edufy\Wire\Fence;

interface AccessEpochFenceInterface
{
    /** @throws PolicyEpochDriftException */
    public function assertCurrent(string $scopeKey, int $expectedEpoch): void;
}
