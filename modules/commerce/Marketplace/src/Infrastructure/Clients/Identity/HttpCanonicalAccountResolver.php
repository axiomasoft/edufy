<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Clients\Identity;

use DomainException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Marketplace\Application\Ports\Identity\CanonicalAccountResolver;

/**
 * effectiveId reads identity.principal.resolve outside transactions. assertWritable stays the in-transaction
 * K1 SQL guard (shared row lock, no HTTP under a transaction) — it is not a wire call.
 */
final readonly class HttpCanonicalAccountResolver implements CanonicalAccountResolver
{
    public function __construct(private IdentityPrincipals $principals) {}

    public function effectiveId(string $userId): string
    {
        $canonical = $this->principals->one($userId, 'canonical_account_resolver.effective_id')['canonical_id'];
        if (! is_string($canonical)) {
            throw new DomainException('Canonical account is unavailable.');
        }

        return $canonical;
    }

    public function assertWritable(string $userId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Canonical reference guard requires an open transaction.');
        }
        DB::select('SELECT identity.assert_canonical_reference_v1(?::uuid)', [$userId]);
    }
}
