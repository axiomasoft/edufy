<?php

declare(strict_types=1);

namespace Tutoring\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Tutoring\Application\Ports\Identity\AccountReader;

/** C3.2: learning is skeleton_not_implemented; no use case calls identity yet. Every call throws before any SQL/IO. */
final class IdentityAccountReader implements AccountReader
{
    public function exists(string $accountId): bool
    {
        throw new CapabilityUnavailable('learning.identity.account_reader.exists', 'identity', 'skeleton_not_implemented');
    }
}
