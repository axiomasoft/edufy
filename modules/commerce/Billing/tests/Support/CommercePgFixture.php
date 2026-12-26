<?php

declare(strict_types=1);

namespace Billing\Tests\Support;

use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\Process\Process;

/** Module tests normally get an empty, run-marked database. The ACL matrix needs the actual service LOGINs. */
final class CommercePgFixture
{
    private static array $env = [];

    private static bool $migrated = false;

    public static function install(bool $schemaInstalled = false): void
    {
        $db = DB::connection('pgsql');
        if (self::$env === []) {
            $run = getenv('TEST_RUN_ID');
            $name = $db->scalar('SELECT current_database()');
            if (! $run || $name !== 'edufy_'.$run.'_test' || $db->scalar(
                "SELECT shobj_description(oid,'pg_database') FROM pg_database WHERE datname=current_database()"
            ) !== 'edufy-test-run:'.$run) {
                throw new LogicException('Commerce integration fixture requires the current run-owned module database');
            }
            if ((int) $db->scalar('SHOW server_version_num') < 190000) {
                throw new LogicException('Commerce acceptance requires PostgreSQL 19');
            }
            if ($db->scalar("SELECT EXISTS (SELECT FROM pg_database WHERE NOT datistemplate AND datname <> 'postgres'
                AND shobj_description(oid,'pg_database') IS DISTINCT FROM ?)", ['edufy-test-run:'.$run])) {
                throw new LogicException('Commerce role fixture requires a dedicated test cluster');
            }
            self::$env = [
                // The Files scanner needs an asynchronous queue when migrate all boots its app.
                'QUEUE_CONNECTION' => 'database',
                'EDUFY_DB_HOST' => $db->getConfig('host'), 'EDUFY_DB_PORT' => (string) $db->getConfig('port'),
                'EDUFY_DB_DATABASE' => $name, 'EDUFY_DB_ADMIN_USER' => $db->getConfig('username'),
                'EDUFY_DB_ADMIN_PASSWORD' => $db->getConfig('password'),
            ];
            $roles = json_decode(self::command('roles'), true, flags: JSON_THROW_ON_ERROR)['roles'];
            // Reprovisioning must preserve the LOGINs the runner issued to sibling owner fixtures.
            $runtimes = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS') ?: '{}', true, flags: JSON_THROW_ON_ERROR);
            $passwords = array_column($runtimes, 'password', 'username');
            if ($runtime = getenv('EDUFY_TEST_OWNER_RUNTIME')) {
                $passwords[$runtime] = getenv('EDUFY_TEST_OWNER_PASSWORD');
            }
            foreach ($roles as $role) {
                if ($role['login']) {
                    self::$env['EDUFY_DB_PASSWORD_'.strtoupper($role['role'])] = $passwords[$role['role']] ?? bin2hex(random_bytes(24));
                }
            }
            self::command('provision');
        }
        // RefreshDatabase can replace the service tables with administrator-owned copies.
        // Reinstall through the real migrator so its grants and RLS checks use service ownership.
        if (! $schemaInstalled && $db->scalar(<<<'SQL'
            SELECT EXISTS (SELECT FROM pg_catalog.pg_class WHERE oid = to_regclass('commerce.migrations')
                AND pg_catalog.pg_get_userbyid(relowner) = session_user)
            SQL)) {
            $run = getenv('TEST_RUN_ID');
            if (! OwnerAdmission::guardedDatabaseOwner($db) || self::$env['EDUFY_DB_DATABASE'] !== 'edufy_'.$run.'_test') {
                throw new LogicException('Commerce reset requires the guarded module database owner');
            }
            self::$env['EDUFY_DB_DISPOSABLE'] = '1';
            try {
                self::command('reset', 'commerce');
            } finally {
                unset(self::$env['EDUFY_DB_DISPOSABLE']);
            }
            self::$migrated = false;
        }
        if (! $schemaInstalled && ! self::$migrated) {
            self::command('migrate', 'all');
            // Subsequent RefreshDatabase cases must rebuild after committed service fixtures.
            RefreshDatabaseState::$migrated = false;
            self::$migrated = true;
        }
        foreach (['commerce' => 'runtime', 'commerce_maintenance' => 'maintenance'] as $name => $role) {
            $key = "database.connections.{$name}.password";
            $password = self::$env['EDUFY_DB_PASSWORD_COMMERCE_'.strtoupper($role)];
            if (config($key) !== $password) {
                config([$key => $password]);
                DB::purge($name);
            }
        }
    }

    /** Exercise destructive package down() only on the dedicated clean-install database. */
    public static function cleanInstall(callable $test): void
    {
        $db = DB::connection('pgsql');
        if (! OwnerAdmission::guardedDatabaseOwner($db)) {
            throw new LogicException('Clean install requires the guarded module database owner');
        }
        self::install(schemaInstalled: true);
        $run = getenv('TEST_RUN_ID');
        $name = 'edufy_clean_'.$run;
        $previous = self::$env;
        $admin = DB::build(['name' => 'clean_admin'] + $db->getConfig());
        $admin->unprepared("CREATE DATABASE {$name}");
        try {
            $admin->unprepared("COMMENT ON DATABASE {$name} IS 'edufy-test-run:{$run}'");
            self::$env['EDUFY_DB_DATABASE'] = $name;
            self::$env['EDUFY_DB_DISPOSABLE'] = '1';
            self::command('provision');
            self::command('migrate', 'commerce');
            $clean = DB::build(['name' => 'clean_probe', 'database' => $name] + $db->getConfig());
            try {
                $test($clean);
            } finally {
                DB::purge('clean_probe');
            }
        } finally {
            self::$env = $previous;
            $admin->unprepared("DROP DATABASE {$name}");
            DB::purge('clean_admin');
        }
    }

    public static function command(string ...$args): string
    {
        $root = dirname(__DIR__, 5);
        $process = new Process([PHP_BINARY, $root.'/tools/bin/db', ...$args], $root, self::$env, timeout: 600);

        return $process->mustRun()->getOutput();
    }
}
