<?php

declare(strict_types=1);

namespace Edufy\Tools\Testing;

use Edufy\Testing\ServiceWorker;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/** Real fixture apps in independent processes, with runner-selected runtime LOGINs and guarded resources. */
final class OwnerApplications
{
    private array $servers = [];

    public static function boot(string $service): void
    {
        $root = dirname(__DIR__, 2);
        $app = $root.'/apps/'.$service;
        require $app.'/vendor/autoload.php';
        ServiceWorker::boot();
        $expected = json_decode((string) getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR)[$service] ?? null;
        if (getenv('APP_ENV') !== 'testing' || ! is_array($expected)
            || DB::selectOne('SELECT session_user AS login')->login !== $expected['username']) {
            throw new RuntimeException('Owner app fixture requires its runner-selected runtime LOGIN.');
        }
        $credentials = json_decode(getenv('EDUFY_TEST_WIRE_CREDENTIALS') ?: '[]', true, flags: JSON_THROW_ON_ERROR);
        // AiCore's module config predates the service ID; keep fixture grants on the actual owner registry.
        config()->set(($service === 'ai' ? 'aicore' : $service).'.wire.credentials', $credentials);
    }

    public function run(string $service, string $script, array $input, array $extraEnv = []): array
    {
        $root = dirname(__DIR__, 2);
        $path = realpath($root.'/'.$script);
        if ($path === false || ! str_starts_with($path, $root.'/modules/'.$service.'/') || ! str_contains($path, '/tests/Fixtures/')) {
            throw new RuntimeException('Fixture script must belong to the selected owner tests.');
        }
        $process = new Process([PHP_BINARY, $path, json_encode($input, JSON_THROW_ON_ERROR)], $root, $this->environment($service, $extraEnv));
        $process->setTimeout(30);
        $diagnostic = getenv('EDUFY_GDET_DIAGNOSTIC') === '1' && getenv('APP_ENV') === 'testing'
            && $service === 'identity' && basename($path) === 'government-reviewer-admission.php';
        if ($diagnostic) {
            $started = hrtime(true);
            $process->start();
            error_log('gdet.identity.fixture '.json_encode(['event' => 'start', 'pid' => $process->getPid()], JSON_THROW_ON_ERROR));
            try {
                $snapshotted = false;
                while ($process->isRunning()) {
                    if (! $snapshotted && hrtime(true) - $started >= 29_000_000_000) {
                        $snapshotted = true;
                        $this->diagnosticWaitSnapshot();
                    }
                    $process->checkTimeout();
                    usleep(100_000);
                }
                $process->wait();
                if (! $process->isSuccessful()) {
                    throw new ProcessFailedException($process);
                }
                error_log('gdet.identity.fixture '.json_encode([
                    'event' => 'end', 'elapsed_ms' => round((hrtime(true) - $started) / 1_000_000, 3),
                    'exit' => $process->getExitCode(),
                ], JSON_THROW_ON_ERROR));
            } catch (ProcessTimedOutException $error) {
                if (! $snapshotted) {
                    $this->diagnosticWaitSnapshot();
                }
                error_log('gdet.identity.fixture '.json_encode([
                    'event' => 'timeout', 'elapsed_ms' => round((hrtime(true) - $started) / 1_000_000, 3),
                ], JSON_THROW_ON_ERROR));
                throw $error;
            }
        } else {
            $process->mustRun();
        }

        try {
            return json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new RuntimeException('Owner fixture returned invalid JSON: '.substr($process->getOutput(), 0, 2000), previous: $error);
        }
    }

    private function diagnosticWaitSnapshot(): void
    {
        try {
            $connection = config('database.connections.pgsql');
            $pdo = new \PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']),
                (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [\PDO::ATTR_TIMEOUT => 2]);
            $pdo->exec("SET statement_timeout = '2000ms'");
            $rows = $pdo->query("SELECT pid, usename, state, wait_event_type, wait_event, pg_blocking_pids(pid) AS blockers
                FROM pg_stat_activity WHERE datname = current_database() AND backend_type = 'client backend'
                ORDER BY pid LIMIT 32")->fetchAll(\PDO::FETCH_ASSOC);
            error_log('gdet.identity.pg_wait '.json_encode(['rows' => $rows], JSON_THROW_ON_ERROR));
        } catch (Throwable $error) {
            error_log('gdet.identity.pg_wait '.json_encode(['error_class' => $error::class], JSON_THROW_ON_ERROR));
        }
    }

    public static function address(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new RuntimeException('Cannot allocate owner HTTP fixture port.');
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        return $address;
    }

    public function serve(string $service, array $credentials, array $extraEnv = [], ?string $address = null, ?string $router = null): string
    {
        $root = dirname(__DIR__, 2);
        if ($router !== null) {
            $router = realpath($root.'/'.$router);
            if ($router === false || ! str_starts_with($router, $root.'/modules/'.$service.'/') || ! str_contains($router, '/tests/Fixtures/')) {
                throw new RuntimeException('HTTP fixture router must belong to the selected owner tests.');
            }
        }
        $env = $this->environment($service, $extraEnv + ['EDUFY_TEST_WIRE_CREDENTIALS' => json_encode($credentials, JSON_THROW_ON_ERROR),
            'EDUFY_TEST_SERVICE' => $service, 'PHP_CLI_SERVER_WORKERS' => '4']);
        $address ??= self::address();
        $log = getenv('EDUFY_TEST_APP').'/storage/framework/testing/runs/'.getenv('TEST_RUN_ID').'/owner-'.$service.'.log';
        // Every request boots the app; the image's installed OPcache is off for the CLI. Timestamps stay validated on each
        // request so edited sources and fixtures are never served stale. Only these server children are affected.
        $proc = proc_open([PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=1', '-d', 'opcache.revalidate_freq=0',
            '-S', $address, $router ?? __DIR__.'/owner-app-router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__, 2), $env);
        if (! is_resource($proc)) {
            throw new RuntimeException('Cannot start owner HTTP fixture.');
        }
        fclose($pipes[0]);
        $this->servers[] = $proc;
        for ($i = 0; $i < 400; $i++) {
            $connection = @stream_socket_client('tcp://'.$address, $errno, $error, 0.05);
            if ($connection !== false) {
                fclose($connection);

                return 'http://'.$address;
            }
            if (! proc_get_status($proc)['running']) {
                break;
            }
            usleep(5_000);
        }
        throw new RuntimeException('Owner HTTP fixture did not become ready; see '.$log);
    }

    private function environment(string $service, array $extra): array
    {
        $runtimes = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS') ?: '{}', true, flags: JSON_THROW_ON_ERROR);
        $runtime = $runtimes[$service] ?? null;
        if (getenv('APP_ENV') !== 'testing' || ! is_array($runtime)) {
            throw new RuntimeException('Owner app fixture is not declared by the canonical runner.');
        }
        $env = getenv();
        // Symfony Process merges this map with the parent's environment. An omitted key would be inherited again.
        $env['EDUFY_TEST_PROVIDERS'] = '';

        return array_replace($env, $extra, ['EDUFY_TEST_APP' => dirname(__DIR__, 2).'/apps/'.$service,
            'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'], 'DB_SCHEMA' => $service,
            'EDUFY_TEST_DB_OWNER' => $runtime['database_owner'], 'EDUFY_TEST_DATABASE' => 'guarded',
            'TEST_QUEUE_MODE' => $extra['TEST_QUEUE_MODE'] ?? 'database']);
    }

    public function stop(): void
    {
        foreach ($this->servers as $process) {
            $status = proc_get_status($process);
            if ($status['running']) {
                $children = new Process(['ps', '--no-headers', '-o', 'pid', '--ppid', (string) $status['pid']]);
                $children->run();
                foreach (preg_split('/\s+/', trim($children->getOutput()), flags: PREG_SPLIT_NO_EMPTY) as $pid) {
                    posix_kill((int) $pid, SIGKILL);
                }
                proc_terminate($process, SIGKILL);
            }
            proc_close($process);
        }
        $this->servers = [];
    }

    public function __destruct()
    {
        $this->stop();
    }
}
