<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Identity;

use Contingent\Application\Ports\Identity\AccountReader;
use Contingent\Infrastructure\Clients\Identity\IdentityPrincipals;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Account existence through the Identity-owned K1 function identity.assert_canonical_reference_v1 (granted
 * to school_runtime): an absent or merged account is not canonical. No identity table is read. The platform
 * administrator fact is identity.principal.resolve (outside transactions).
 */
final readonly class CanonicalAccountReader implements AccountReader
{
    public function __construct(private IdentityPrincipals $principals) {}

    public function notificationRecipientIds(array $userIds): array
    {
        return array_values(array_filter(array_values(array_unique($userIds)), fn (string $id): bool => $this->exists($id)));
    }

    public function exists(string $userId): bool
    {
        if (! Str::isUuid($userId)) {
            return false;
        }
        try {
            DB::transaction(static fn () => DB::select('SELECT identity.assert_canonical_reference_v1(?::uuid)', [$userId]));
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['23503', '23514'], true)) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    public function prefetch(array $userIds): void
    {
        $this->principals->prefetch($userIds, 'account_reader.prefetch');
    }

    public function isPlatformAdministrator(string $userId): bool
    {
        return Str::isUuid($userId) && $this->principals->one($userId, 'account_reader.is_platform_administrator')['platform_administrator'] === true;
    }
}
