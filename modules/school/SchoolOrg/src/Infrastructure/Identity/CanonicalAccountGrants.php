<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Identity;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SchoolOrg\Application\Ports\Identity\AccountGrants;

/**
 * Merge state through the Identity-owned K1 function identity.assert_canonical_reference_v1 (granted to
 * school_runtime), in a savepoint: works inside the caller's write transaction, no HTTP under SQL locks (D-13/D-15).
 * An absent or merged account is not canonical and so holds no school roles.
 */
final readonly class CanonicalAccountGrants implements AccountGrants
{
    public function isMerged(string $userId): bool
    {
        if (! Str::isUuid($userId)) {
            return true;
        }
        try {
            DB::transaction(static fn () => DB::select('SELECT identity.assert_canonical_reference_v1(?::uuid)', [$userId]));
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['23503', '23514'], true)) {
                return true;
            }

            throw $e;
        }

        return false;
    }
}
