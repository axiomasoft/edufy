<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Identity\ErasureTombstones;

/** A2.4: identity capability is not available in the commerce service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityErasureTombstones implements ErasureTombstones
{
    public function ensureErasureTombstone(string $tombstoneId): void
    {
        throw new CapabilityUnavailable('commerce.identity.erasure_tombstones.ensureErasureTombstone', 'identity', 'pending:commerce.identity.erasure_tombstones.ensureErasureTombstone');
    }
}
