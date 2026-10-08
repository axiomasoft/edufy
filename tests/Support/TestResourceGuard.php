<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Application;
use RuntimeException;

final class TestResourceGuard
{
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
        return 'edufy_'.self::runId().'_test';
    }

    public static function storageRoot(): string
    {
        return dirname(__DIR__, 2).'/storage/framework/testing/runs/'.self::runId();
    }

    public static function configure(): void
    {
        if (is_file(dirname(__DIR__, 2).'/bootstrap/cache/config.php')) {
            throw new RuntimeException('Тестовый запуск запрещён при bootstrap/cache/config.php; очистите config cache вне тестового входа.');
        }

        if (getenv('DB_URL') !== false && getenv('DB_URL') !== '') {
            throw new RuntimeException('Тестовый вход запрещает DB_URL. Удалите DB_URL и повторите preflight.');
        }
        if (getenv('REDIS_URL') !== false && getenv('REDIS_URL') !== '') {
            throw new RuntimeException('Тестовый вход запрещает REDIS_URL до отдельного run-scoped Redis contract.');
        }

        $id = self::runId();
        self::assertLegacyComposition();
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
            'MESSENGER_DRIVER' => 'fake',
            'PULSE_ENABLED' => 'false',
            'TELESCOPE_ENABLED' => 'false',
            'NIGHTWATCH_ENABLED' => 'false',
        ];

        foreach ($values as $key => $value) {
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }
    }

    public static function assertSafe(Application $app): void
    {
        $id = self::runId();
        $database = self::databaseName();
        $root = self::storageRoot();
        $config = $app['config'];

        if ($app->configurationIsCached()) {
            throw new RuntimeException('Тестовый запуск запрещён при bootstrap/cache/config.php; очистите config cache вне тестового входа.');
        }

        if ($app->environment() !== 'testing' || $config->get('database.default') !== 'pgsql') {
            throw new RuntimeException('Тестовый запуск требует APP_ENV=testing и DB_CONNECTION=pgsql.');
        }

        $connectionConfig = $config->get('database.connections.pgsql', []);
        if (($connectionConfig['url'] ?? null) !== null && ($connectionConfig['url'] ?? '') !== '') {
            throw new RuntimeException('DB_URL перенаправляет тестовую БД; удалите его до preflight.');
        }
        if (($connectionConfig['host'] ?? null) !== 'pgsql'
            || (string) ($connectionConfig['port'] ?? '') !== '5432'
            || ($connectionConfig['database'] ?? null) !== $database) {
            throw new RuntimeException("Тестовый DSN должен вести в pgsql:5432/{$database}; проверьте DB_HOST, DB_PORT и DB_DATABASE.");
        }

        if (! is_dir($root) || is_link($root) || realpath($root) !== $root
            || $app->storagePath() !== $root) {
            throw new RuntimeException("Тестовое storage должно быть отдельным каталогом {$root}; создайте среду через make test-env-create.");
        }
        $marker = $root.'/.edufy-test-run';
        if (! is_file($marker) || is_link($marker) || trim((string) file_get_contents($marker)) !== $id) {
            throw new RuntimeException('Storage ownership marker не совпадает с TEST_RUN_ID. DDL остановлен.');
        }

        foreach (['testing', 'local', 'public', 's3'] as $disk) {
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
        if ($config->get('cache.default') !== $cache
            || $config->get('cache.prefix') !== 'edufy_'.$id.'_cache_'
            || ! in_array($config->get('cache.stores.database.connection'), [null, 'pgsql'], true)
            || $config->get('session.driver') !== 'array'
            || $config->get('queue.default') !== $queue
            || $config->get('queue.connections.database.queue') !== 'edufy_'.$id
            || ! in_array($config->get('queue.connections.database.connection'), [null, 'pgsql'], true)
            || $config->get('database.redis.default.host') !== 'test-resources-disabled.invalid'
            || $config->get('database.redis.options.prefix') !== 'edufy_'.$id.'_redis_'
            || $config->get('mail.default') !== 'array'
            || $config->get('broadcasting.default') !== null
            || $config->get('messenger.driver') !== 'fake') {
            throw new RuntimeException('Небезопасный cache/session/queue/mail/external driver; проверьте test resource configuration.');
        }

        $connection = $app['db']->connection();
        if ($connection->getDatabaseName() !== $database) {
            throw new RuntimeException('Laravel выбрал другую БД до test DDL.');
        }
        $actual = $connection->selectOne(<<<'SQL'
            SELECT current_database() AS name, host(inet_server_addr()) AS host,
                inet_server_port() AS port, current_user AS current_role, session_user AS session_role,
                r.rolcanlogin AS can_login, pg_get_userbyid(d.datdba) AS database_owner,
                shobj_description(d.oid, 'pg_database') AS ownership_marker
            FROM pg_database d JOIN pg_roles r ON r.rolname = session_user
            WHERE d.datname = current_database()
            SQL);
        $allowedHosts = gethostbynamel('pgsql') ?: [];
        if ($actual === null || $actual->name !== $database || (int) $actual->port !== 5432
            || ! in_array($actual->host, $allowedHosts, true)) {
            throw new RuntimeException('Фактическое PostgreSQL подключение не совпадает с pgsql:5432/'.$database.'. DDL остановлен.');
        }

        self::assertDatabaseIdentity($actual, (string) ($connectionConfig['username'] ?? ''));
        self::assertLegacyComposition();
        if (getenv('TEST_LEGACY_COMPOSITION') !== false) {
            foreach (['billing.payment.driver', 'aicore.llm.driver', 'aicore.voice.driver', 'social.driver'] as $driver) {
                if ($config->get($driver) !== 'fake') {
                    throw new RuntimeException('Legacy baseline requires explicit fake external drivers. DDL остановлен.');
                }
            }
        }
    }

    /** Read-only preflight result, also exercised by standalone negative fixtures. */
    public static function assertDatabaseIdentity(object $actual, string $expectedLogin): void
    {
        if ($expectedLogin === '' || ($actual->current_role ?? null) !== $expectedLogin
            || ($actual->session_role ?? null) !== $expectedLogin
            || ! in_array($actual->can_login ?? null, [true, 1, '1', 't'], true)
            || ($actual->database_owner ?? null) !== $expectedLogin
            || ($actual->ownership_marker ?? null) !== 'edufy-test-run:'.self::runId()) {
            throw new RuntimeException('PostgreSQL LOGIN/current_user/session_user, owner или ownership marker не совпадают с test run. DDL остановлен.');
        }
    }

    private static function assertLegacyComposition(): void
    {
        $name = getenv('TEST_LEGACY_COMPOSITION');
        if ($name === false) {
            return;
        }

        $path = self::storageRoot().'/.edufy-legacy-composition.json';
        if ($name !== 'a1-legacy-all-providers' || ! is_file($path) || is_link($path)) {
            throw new RuntimeException('Named legacy composition evidence is required before baseline boot.');
        }
        $evidence = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $inputs = ['bootstrap/app.php', 'bootstrap/providers.php', 'composer.json', 'composer.lock',
            'phpunit.xml', 'tests/bootstrap.php', 'tests/Pest.php', 'tests/TestCase.php'];
        if (($evidence['name'] ?? null) !== $name || ($evidence['run_id'] ?? null) !== self::runId()
            || ($evidence['source_revision'] ?? null) !== '94bae3c5a1955a993d90527686206cadb0d3e3ac'
            || ($evidence['guard_sha256'] ?? null) !== hash_file('sha256', __FILE__)
            || ! is_array($evidence['inputs'] ?? null)
            || array_keys($evidence['inputs']) !== $inputs) {
            throw new RuntimeException('Legacy composition identity/digest does not match baseline evidence.');
        }
        foreach ($inputs as $input) {
            if ($evidence['inputs'][$input] !== hash_file('sha256', dirname(__DIR__, 2).'/'.$input)) {
                throw new RuntimeException('Legacy composition input changed: '.$input);
            }
        }
    }
}
