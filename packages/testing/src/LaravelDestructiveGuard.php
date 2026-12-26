<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Edufy\Kernel\Database\MigrationDownGuard;
use Edufy\Kernel\Database\MigrationDownGuardConfig;
use Edufy\Kernel\Sql\SqlStatementAnalyzer;
use RuntimeException;

/**
 * Runtime guard blocking accidental destructive SQL DDL or migration rollbacks outside disposable test DBs.
 */
final class LaravelDestructiveGuard
{
    public static function assertSqlSafe(string $sql, string $appEnv, string $databaseName): void
    {
        if ($appEnv === 'testing' && str_ends_with($databaseName, '_test')) {
            return;
        }
        $analysis = SqlStatementAnalyzer::analyze($sql);
        if ($analysis->hasDestructiveDdl) {
            throw new RuntimeException(sprintf(
                'Destructive DDL blocked against non-disposable DB "%s" (APP_ENV=%s).',
                $databaseName,
                $appEnv,
            ));
        }
    }

    public static function assertRollbackAllowed(MigrationDownGuardConfig $config): void
    {
        MigrationDownGuard::assertAllowed($config);
    }
}
