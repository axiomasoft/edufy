<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Marketplace\Application\Ports\Identity\CanonicalAccountResolver;

/** effectiveId and historyIds stay fail-closed. assertWritable calls the identity guard on this connection. */
final class IdentityCanonicalAccountResolver implements CanonicalAccountResolver
{
    public function effectiveId(string $userId): string
    {
        throw new CapabilityUnavailable('commerce.identity.canonical_account_resolver.effectiveId', 'identity', 'K1 returns void');
    }

    public function historyIds(string $userId): array
    {
        throw new CapabilityUnavailable('commerce.identity.canonical_account_resolver.historyIds', 'identity', 'K1 returns void');
    }

    public function assertWritable(string $userId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Canonical reference guard requires an open transaction.');
        }
        DB::select('SELECT identity.assert_canonical_reference_v1(?::uuid)', [$userId]);
    }
}
