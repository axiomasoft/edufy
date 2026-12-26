<?php

declare(strict_types=1);

namespace Files\Infrastructure\Composition;

use Illuminate\Database\Connection;

final class FilesRunDatabase
{
    public static function admits(Connection $db, bool $allowMaintenance = false): bool
    {
        $run = getenv('TEST_RUN_ID');
        if (! is_string($run) || ! preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $run)) {
            return false;
        }

        $identity = $db->selectOne(<<<'SQL'
            SELECT datname, pg_catalog.shobj_description(oid, 'pg_database') AS marker,
                   pg_catalog.pg_get_userbyid(datdba) AS owner, session_user AS login
            FROM pg_catalog.pg_database WHERE datname = pg_catalog.current_database()
            SQL, useReadPdo: false);

        return $identity !== null
            && in_array($identity->datname, ['edufy_clean_'.$run, 'edufy_'.$run.'_test'], true)
            && $identity->marker === 'edufy-test-run:'.$run
            && ($identity->login === $identity->owner || ($allowMaintenance && $identity->login === 'files_maintenance'));
    }
}
