<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Unavailable;

use Contingent\Application\Ports\Identity\CanonicalAccountResolver;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: identity capability is not available in the school service until pending:B2.2; every call throws before any SQL/IO. */
final class IdentityCanonicalAccountResolver implements CanonicalAccountResolver
{
    public function effectiveId(string $userId): string
    {
        throw new CapabilityUnavailable('school.identity.canonical_account_resolver.effectiveId', 'identity', 'pending:B2.2');
    }

    public function historyIds(string $userId): array
    {
        throw new CapabilityUnavailable('school.identity.canonical_account_resolver.historyIds', 'identity', 'pending:B2.2');
    }

    public function assertWritable(string $userId): void
    {
        throw new CapabilityUnavailable('school.identity.canonical_account_resolver.assertWritable', 'identity', 'pending:B2.2');
    }
}
