<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Illuminate\Foundation\Application;
use RuntimeException;

/**
 * Run-scoped test resources for any Edufy application (service app, module package or legacy root):
 * PostgreSQL pgsql:5432/edufy_<TEST_RUN_ID>_test owned by the login role and COMMENTed
 * "edufy-test-run:<id>", storage under <basePath>/storage/framework/testing/runs/<id> with a
 * ".edufy-test-run" marker, array/sync drivers and run-prefixed cache/queue/redis names; Laravel bootstrap caches
 * (services/packages/config/routes/events) live in the run storage too, so parallel runs never share a manifest.
 * Fails closed before any DDL when one of these does not hold.
 *
 * Modes: `configure(..., database: false)` points DB_HOST at an unresolvable host (unit suites, schema-less
 * services: any SQL fails); `assertSafe(..., databaseOwner: <role>)` accepts a non-superuser service LOGIN that is NOT
 * the database owner (component suites run as <schema>_runtime on a database owned by the run's admin login) while
 * the run marker, host, port and database name stay mandatory.
 */
final class TestResourceGuard
{
    /** @var list<string> */
    public const array DEFAULT_DISKS = ['testing', 'local', 'public'];

    /** DB_HOST of runs without a database: never resolves, so every connection attempt fails. */
    // No-database runs point at a closed local port: the attempt fails at once (an unresolvable name can be answered by
    // a resolving proxy and hang until the connect timeout) and can never reach a real PostgreSQL.
    public const string DISABLED_DB_HOST = '127.0.0.1';

    public const string DISABLED_DB_PORT = '1';

    public const string STORAGE_MARKER_FILE = '.edufy-test-run';

    /** @var array<string, string> */
    private const array BOOTSTRAP_CACHES = ['APP_SERVICES_CACHE' => 'services.php', 'APP_PACKAGES_CACHE' => 'packages.php',
        'APP_CONFIG_CACHE' => 'config.php', 'APP_ROUTES_CACHE' => 'routes-v7.php', 'APP_EVENTS_CACHE' => 'events.php'];

    private static ?string $basePath = null;

    public static function useBasePath(string $basePath): void
    {
        $real = realpath($basePath);
        if ($real === false || ! is_dir($real)) {
            throw new RuntimeException("Test base path does not exist: {$basePath}");
        }
        self::$basePath = $real;
    }

    public static function basePath(): string
    {
        return self::$basePath ?? throw new RuntimeException('TestResourceGuard::useBasePath()/configure() must be called first.');
    }

    public static function runId(): string
    {
        $id = getenv('TEST_RUN_ID');

        if (! is_string($id) || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $id) !== 1) {
            throw new RuntimeException('TEST_RUN_ID обязателен: задайте уникальный id из [a-z0-9_] и создайте среду через make test-env-create TEST_RUN_ID=<id>.');
        }

        return $id;
    }

    public static function databaseName(): string
    {
        $token = Postgres\TokenDatabase::token();

        return $token === null
            ? 'edufy_'.self::runId().'_test'
            : 'edufy_'.self::runId().'_w'.$token.'_test';
    }

    public static function storageRoot(): string
    {
        $token = Postgres\TokenDatabase::token();
        $base = self::basePath().'/storage/framework/testing/runs/'.self::runId();

        return $token === null ? $base : $base.'/w'.$token;
    }

    /**
     * Pins the process environment to run-owned resources. Call before the application is created.
     *
     * @param  array<string, string>  $extraEnv  application-specific safe values (e.g. fake external drivers)
     */
    public static function configure(string $basePath, array $extraEnv = [], bool $database = true): void
    {
        self::useBasePath($basePath);
        if (is_file(self::basePath().'/bootstrap/cache/config.php')) {
            throw new RuntimeException('Тестовый запуск запрещён при bootstrap/cache/config.php; очистите config cache вне тестового входа.');
        }

        foreach (['DB_URL' => 'Тестовый вход запрещает DB_URL. Удалите DB_URL и повторите preflight.',
            'REDIS_URL' => 'Тестовый вход запрещает REDIS_URL до отдельного run-scoped Redis contract.'] as $forbidden => $message) {
            if (getenv($forbidden) !== false && getenv($forbidden) !== '') {
                throw new RuntimeException($message);
            }
        }

        $id = self::runId();
        $queueMode = getenv('TEST_QUEUE_MODE');
        if ($queueMode !== false && ! in_array($queueMode, ['sync', 'database'], true)) {
            throw new RuntimeException('TEST_QUEUE_MODE допускает только sync или database.');
        }
        $cacheMode = getenv('TEST_CACHE_MODE');
        if ($cacheMode !== false && ! in_array($cacheMode, ['array', 'database'], true)) {
            throw new RuntimeException('TEST_CACHE_MODE допускает только array или database.');
        }

        $values = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE' => self::databaseName(),
            'LARAVEL_STORAGE_PATH' => self::storageRoot(),
            'FILESYSTEM_DISK' => 'testing',
            'CACHE_STORE' => $cacheMode ?: 'array',
            'CACHE_PREFIX' => 'edufy_'.$id.'_cache_',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => $queueMode ?: 'sync',
            'DB_QUEUE' => 'edufy_'.$id,
            'REDIS_HOST' => 'test-resources-disabled.invalid',
            'REDIS_PREFIX' => 'edufy_'.$id.'_redis_',
            'MAIL_MAILER' => 'array',
            'BROADCAST_CONNECTION' => 'null',
            'PULSE_ENABLED' => 'false',
            'TELESCOPE_ENABLED' => 'false',
            'NIGHTWATCH_ENABLED' => 'false',
            ...$extraEnv,
        ];
        if (! $database) {
            $values['DB_HOST'] = self::DISABLED_DB_HOST;
            $values['DB_PORT'] = self::DISABLED_DB_PORT;
        }
        foreach (self::BOOTSTRAP_CACHES as $key => $file) {
            $values[$key] = self::storageRoot().'/bootstrap/cache/'.$file;
        }
        // The run storage itself is created by the runner (with its marker); its cache directory is ours to add.
        if (is_dir(self::storageRoot()) && ! is_dir(self::storageRoot().'/bootstrap/cache')) {
            mkdir(self::storageRoot().'/bootstrap/cache', 0o777, true);
        }

        foreach ($values as $key => $value) {
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }
    }

    /**
     * Read-only preflight of a created application before any DDL.
     *
     * @param  array<string, mixed>  $requiredConfig  extra config values that must hold (e.g. fake drivers)
     * @param  list<string>  $disks  filesystem disks that must be local inside the run storage
     */
    public static function assertSafe(Application $app, array $requiredConfig = [], array $disks = self::DEFAULT_DISKS,
        bool $withDatabase = true, ?string $databaseOwner = null): void
    {
        $id = self::runId();
        $database = self::databaseName();
        $root = self::storageRoot();
        $config = $app['config'];

        if ($app->configurationIsCached() || is_file($app->basePath('bootstrap/cache/config.php'))) {
            throw new RuntimeException('Тестовый запуск запрещён при bootstrap/cache/config.php; очистите config cache вне тестового входа.');
        }

        if ($app->environment() !== 'testing' || $config->get('database.default') !== 'pgsql') {
            throw new RuntimeException('Тестовый запуск требует APP_ENV=testing и DB_CONNECTION=pgsql.');
        }

        $connectionConfig = $config->get('database.connections.pgsql', []);
        if (($connectionConfig['url'] ?? null) !== null && ($connectionConfig['url'] ?? '') !== '') {
            throw new RuntimeException('DB_URL перенаправляет тестовую БД; удалите его до preflight.');
        }
        if (! $withDatabase) {
            if (($connectionConfig['host'] ?? null) !== self::DISABLED_DB_HOST
                || (string) ($connectionConfig['port'] ?? '') !== self::DISABLED_DB_PORT
                || ($connectionConfig['database'] ?? null) !== $database) {
                throw new RuntimeException('Запуск без БД требует DB_HOST='.self::DISABLED_DB_HOST.', DB_PORT='.self::DISABLED_DB_PORT.' и DB_DATABASE='.self::databaseName().'.');
            }
        } elseif (($connectionConfig['host'] ?? null) !== 'pgsql'
            || (string) ($connectionConfig['port'] ?? '') !== '5432'
            || ($connectionConfig['database'] ?? null) !== $database) {
            throw new RuntimeException("Тестовый DSN должен вести в pgsql:5432/{$database}; проверьте DB_HOST, DB_PORT и DB_DATABASE.");
        }

        self::assertStorage($app);

        foreach ($disks as $disk) {
            $diskConfig = $config->get('filesystems.disks.'.$disk, []);
            $diskRoot = $diskConfig['root'] ?? null;
            if (($diskConfig['driver'] ?? null) !== 'local' || ! is_string($diskRoot)
                || ! str_starts_with($diskRoot, $root.'/')) {
                throw new RuntimeException("Диск {$disk} должен быть локальным внутри storage запуска {$id}.");
            }
        }
        if ($config->get('filesystems.default') !== 'testing') {
            throw new RuntimeException('Тестовый диск по умолчанию должен быть testing.');
        }

        $queue = getenv('TEST_QUEUE_MODE') ?: 'sync';
        $cache = getenv('TEST_CACHE_MODE') ?: 'array';
        $expected = [
            'cache.default' => $cache,
            'cache.prefix' => 'edufy_'.$id.'_cache_',
            'session.driver' => 'array',
            'queue.default' => $queue,
            'queue.connections.database.queue' => 'edufy_'.$id,
            'database.redis.default.host' => 'test-resources-disabled.invalid',
            'database.redis.options.prefix' => 'edufy_'.$id.'_redis_',
            'mail.default' => 'array',
            'broadcasting.default' => null,
            ...$requiredConfig,
        ];
        foreach ($expected as $key => $value) {
            if ($key === 'cache.default' && $config->get($key) === 'tenant' && $config->get('tenant.facilities.cache') === true) {
                continue;
            }
            if ($config->get($key) !== $value) {
                throw new RuntimeException("Небезопасный test resource config: {$key}. Проверьте cache/session/queue/mail/external drivers.");
            }
        }
        if (! in_array($config->get('cache.stores.database.connection'), [null, 'pgsql'], true)
            || ! in_array($config->get('queue.connections.database.connection'), [null, 'pgsql'], true)) {
            throw new RuntimeException('Database cache/queue must use the guarded pgsql connection.');
        }

        foreach (self::BOOTSTRAP_CACHES as $key => $file) {
            if (getenv($key) !== $root.'/bootstrap/cache/'.$file) {
                throw new RuntimeException("Bootstrap cache {$key} должен лежать в storage запуска {$id}.");
            }
        }
        if (! $withDatabase) {
            return;
        }

        $connection = $app['db']->connection();
        if ($connection->getDatabaseName() !== $database) {
            throw new RuntimeException('Laravel выбрал другую БД до test DDL.');
        }
        $actual = $connection->selectOne(<<<'SQL'
            SELECT current_database() AS name, host(inet_server_addr()) AS host,
                inet_server_port() AS port, current_user AS current_role, session_user AS session_role,
                r.rolcanlogin AS can_login, r.rolsuper AS superuser, pg_get_userbyid(d.datdba) AS database_owner,
                shobj_description(d.oid, 'pg_database') AS ownership_marker
            FROM pg_database d JOIN pg_roles r ON r.rolname = session_user
            WHERE d.datname = current_database()
            SQL);
        $allowedHosts = gethostbynamel('pgsql') ?: [];
        if ($actual === null || $actual->name !== $database || (int) $actual->port !== 5432
            || ! in_array($actual->host, $allowedHosts, true)) {
            throw new RuntimeException('Фактическое PostgreSQL подключение не совпадает с pgsql:5432/'.$database.'. DDL остановлен.');
        }

        self::assertDatabaseIdentity($actual, (string) ($connectionConfig['username'] ?? ''), $databaseOwner);
    }

    /** Storage must be the run-owned directory carrying the run marker. */
    public static function assertStorage(Application $app): void
    {
        $id = self::runId();
        $root = self::storageRoot();
        if (! is_dir($root) || is_link($root) || realpath($root) !== $root
            || $app->storagePath() !== $root) {
            throw new RuntimeException("Тестовое storage должно быть отдельным каталогом {$root}; создайте среду через make test-env-create.");
        }
        $marker = $root.'/'.self::STORAGE_MARKER_FILE;
        if (! is_file($marker) || is_link($marker) || trim((string) file_get_contents($marker)) !== $id) {
            throw new RuntimeException('Storage ownership marker не совпадает с TEST_RUN_ID. DDL остановлен.');
        }
    }

    public static function runMarker(): string
    {
        return 'edufy-test-run:'.self::runId();
    }

    /**
     * Read-only preflight result, also exercised by standalone negative fixtures. Without $databaseOwner the login must
     * own the run database; with it (service-role mode) the login must be a different, non-superuser role.
     */
    public static function assertDatabaseIdentity(object $actual, string $expectedLogin, ?string $databaseOwner = null): void
    {
        $owner = $databaseOwner ?? $expectedLogin;
        $serviceRole = $databaseOwner !== null;
        if ($expectedLogin === '' || $owner === '' || ($actual->current_role ?? null) !== $expectedLogin
            || ($actual->session_role ?? null) !== $expectedLogin
            || ! in_array($actual->can_login ?? null, [true, 1, '1', 't'], true)
            || ($actual->database_owner ?? null) !== $owner
            || ($serviceRole && ($expectedLogin === $owner || ! in_array($actual->superuser ?? null, [false, 0, '0', 'f'], true)))
            || ($actual->ownership_marker ?? null) !== self::runMarker()) {
            throw new RuntimeException('PostgreSQL LOGIN/current_user/session_user, owner или ownership marker не совпадают с test run. DDL остановлен.');
        }
    }
}
