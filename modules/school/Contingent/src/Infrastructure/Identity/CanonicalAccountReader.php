<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Identity;

use Contingent\Application\Ports\Identity\AccountReader;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * C1.1: account existence through the Identity-owned K1 function identity.assert_canonical_reference_v1 (B2.2; granted
 * to school_runtime): an absent or merged account is not canonical. No identity table is read. The platform
 * administrator fact stays an Identity API whose owner handler is not implemented yet, so it fails closed.
 */
final readonly class CanonicalAccountReader implements AccountReader
{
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

    public function isPlatformAdministrator(string $userId): bool
    {
        throw new CapabilityUnavailable('school.identity.account_reader.is_platform_administrator', 'identity', 'owner_handler_missing:identity.account_reader.is_platform_administrator');
    }
}
