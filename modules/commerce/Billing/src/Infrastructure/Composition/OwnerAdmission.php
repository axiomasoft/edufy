<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Composition;

use Edufy\Runtime\ServiceCatalog;
use Illuminate\Database\Connection;

final class OwnerAdmission
{
    public static function require(string $capability): void
    {
        ServiceCatalog::requireCapability($capability, 'commerce');
    }

    public static function installationLogin(Connection $db): bool
    {
        return $db->scalar('SELECT session_user') === 'commerce_migrator' || self::guardedDatabaseOwner($db);
    }

    public static function guardedDatabaseOwner(Connection $db): bool
    {
        // RefreshDatabase installs as the owner of the guarded module-suite database.
        $run = getenv('TEST_RUN_ID');

        return app()->environment('testing') && getenv('EDUFY_TEST_DATABASE') === 'guarded'
            && is_string($run) && preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $run) === 1
            && $db->scalar(<<<'SQL'
                SELECT EXISTS (SELECT FROM pg_catalog.pg_database WHERE datname = current_database()
                    AND datname = ? AND pg_catalog.pg_get_userbyid(datdba) = session_user
                    AND pg_catalog.shobj_description(oid, 'pg_database') = ?)
                SQL, ['edufy_'.$run.'_test', 'edufy-test-run:'.$run]);
    }

    public static function resolve(object|false|null $dependency, string $contract): object
    {
        $resolved = is_object($dependency) ? $dependency : app($contract);
        if (! $resolved instanceof $contract) {
            throw new \LogicException('Owner collaborator does not implement '.$contract);
        }

        return $resolved;
    }
}
