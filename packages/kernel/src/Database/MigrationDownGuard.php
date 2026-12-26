<?php

declare(strict_types=1);

namespace Edufy\Kernel\Database;

/**
 * 4-factor guard preventing accidental destructive migration rollbacks.
 */
final class MigrationDownGuard
{
    public static function assertAllowed(MigrationDownGuardConfig $config): void
    {
        if ($config->appEnv !== 'testing') {
            throw new UnsafeMigrationDownException('Migration down() is forbidden outside APP_ENV=testing.');
        }
        if (preg_match($config->disposableDbPattern, $config->databaseName) !== 1) {
            throw new UnsafeMigrationDownException(sprintf('Migration down() refused on non-disposable DB "%s".', $config->databaseName));
        }
        if (! in_array($config->databaseHost, $config->allowedHosts, true)) {
            throw new UnsafeMigrationDownException(sprintf('Migration down() refused on host "%s".', $config->databaseHost));
        }
        if (! $config->explicitConfirm) {
            throw new UnsafeMigrationDownException('Migration down() requires explicit confirmation flag.');
        }
    }
}
