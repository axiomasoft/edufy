<?php

declare(strict_types=1);

namespace Government\Domain\Authorization;

final class GovPermissionCatalog
{
    /** @return list<GovPermission> */
    public static function permissions(): array
    {
        return GovPermission::cases();
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_map(
            static fn (GovPermission $permission): string => 'gov.'.$permission->value,
            self::permissions(),
        );
    }

    public static function isAllowedKey(string $key): bool
    {
        if ($key === 'gov.exports.generate') {
            return true;
        }

        return (bool) preg_match('/^gov(\.[a-z0-9_]+)+\.view$/', $key);
    }
}
