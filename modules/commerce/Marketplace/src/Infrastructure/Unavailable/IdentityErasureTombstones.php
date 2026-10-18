<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Identity\ErasureTombstones;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentityErasureTombstones implements ErasureTombstones
{
    public function ensureErasureTombstone(string $tombstoneId): void
    {
        throw new CapabilityUnavailable('commerce.identity.erasure_tombstones.ensureErasureTombstone', 'identity', 'pending:commerce.identity.erasure_tombstones.ensureErasureTombstone');
    }
}
