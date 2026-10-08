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
        $actual = $connection->selectOne('SELECT current_database() AS name, host(inet_server_addr()) AS host, inet_server_port() AS port');
        $allowedHosts = gethostbynamel('pgsql') ?: [];
        if ($actual === null || $actual->name !== $database || (int) $actual->port !== 5432
            || ! in_array($actual->host, $allowedHosts, true)) {
            throw new RuntimeException('Фактическое PostgreSQL подключение не совпадает с pgsql:5432/'.$database.'. DDL остановлен.');
        }
    }
}
