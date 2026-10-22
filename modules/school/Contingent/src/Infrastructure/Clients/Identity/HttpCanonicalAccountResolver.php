<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Clients\Identity;

use Contingent\Application\Ports\Identity\CanonicalAccountResolver;
use Illuminate\Support\Facades\DB;
use LogicException;

/** historyIds over identity.principal.resolve (outside transactions); assertWritable stays the K1 SQL guard (D-13). */
final readonly class HttpCanonicalAccountResolver implements CanonicalAccountResolver
{
    public function __construct(private IdentityPrincipals $principals) {}

    public function historyIds(string $userId): array
    {
        $ids = $this->principals->one($userId, 'canonical_account_resolver.history_ids')['history_ids'];

        return array_values(array_unique([$userId, ...$ids]));
    }

    public function assertWritable(string $userId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Canonical reference guard requires an open transaction.');
        }
        DB::select('SELECT identity.assert_canonical_reference_v1(?::uuid)', [$userId]);
    }
}
