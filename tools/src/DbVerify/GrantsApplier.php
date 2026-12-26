<?php

declare(strict_types=1);

namespace EdufyTools\DbVerify;

/**
 * Single source of truth for PostgreSQL 19 role suffixes and isolation matrix probes (S07/S08).
 */
final class GrantsApplier
{
    /** @var list<string> */
    public const array ROLE_SUFFIXES = ['_owner', '_migrator', '_maintenance', '_runtime', '_worker'];

    /** @return list<string> */
    #[\NoDiscard]
    public static function rolesForSchema(string $schema): array
    {
        return array_map(static fn (string $suffix): string => $schema.$suffix, self::ROLE_SUFFIXES);
    }

    /** @return list<string> */
    #[\NoDiscard]
    public static function hardeningStatementsForRole(string $role, string $suffix): array
    {
        return match ($suffix) {
            '_runtime' => [
                "ALTER ROLE \"{$role}\" SET statement_timeout = '15s'",
                "ALTER ROLE \"{$role}\" SET lock_timeout = '3s'",
                "ALTER ROLE \"{$role}\" SET idle_in_transaction_session_timeout = '15s'",
            ],
            '_worker' => [
                "ALTER ROLE \"{$role}\" SET statement_timeout = '60s'",
                "ALTER ROLE \"{$role}\" SET lock_timeout = '5s'",
                "ALTER ROLE \"{$role}\" SET idle_in_transaction_session_timeout = '30s'",
            ],
            '_migrator' => [
                "ALTER ROLE \"{$role}\" SET statement_timeout = '300s'",
                "ALTER ROLE \"{$role}\" SET lock_timeout = '10s'",
                "ALTER ROLE \"{$role}\" SET idle_in_transaction_session_timeout = '60s'",
            ],
            default => [],
        };
    }
}
