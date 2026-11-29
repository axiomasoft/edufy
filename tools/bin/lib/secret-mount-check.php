<?php

declare(strict_types=1);

namespace EdufyTools;

use RuntimeException;
use Throwable;

require __DIR__.'/workspace.php';

function mountDrift(string $service, string $item = 'mount'): never
{
    throw new RuntimeException("FAIL: {$service} secret mount drift ({$item})");
}

function pathWithin(string $path, string $directory): bool
{
    return $path === $directory || str_starts_with($path, rtrim($directory, '/').'/');
}

function verifySecretMounts(array $mounts, string $role, string $service, string $root, bool $live = false): void
{
    $target = '/run/secrets/'.$service;
    $required = $service !== 'redis';
    $count = 0;
    foreach ($mounts as $mount) {
        $type = $mount['type'] ?? null;
        $source = $mount['source'] ?? '';
        $destination = rtrim($mount['target'] ?? '', '/');
        if ($required && $destination === $target) {
            if ($type !== 'bind' || $source !== $root.'/'.$service || ($mount['read_only'] ?? null) !== true
                || (! $live && ($mount['bind']['create_host_path'] ?? null) !== false)) {
                mountDrift($role);
            }
            $count++;

            continue;
        }

        $overlapsRoot = false;
        if (str_starts_with($source, '/')) {
            $resolved = realpath($source) ?: $source;
            $overlapsRoot = pathWithin($resolved, $root) || pathWithin($root, $resolved);
        }
        if ($overlapsRoot || pathWithin($destination, '/run/secrets')
            || ($type !== 'tmpfs' && pathWithin('/run/secrets', $destination))
            || in_array(strtoupper(basename($destination)), ['APP_KEY', 'DB_PASSWORD', 'WIRE.JSON', 'POSTGRES_PASSWORD'], true)) {
            mountDrift($role);
        }
    }
    if ($count !== ($required ? 1 : 0)) {
        mountDrift($role);
    }
}

function verifySecretCompose(array $config, ?string $root): void
{
    if (array_key_exists('secrets', $config) || empty($config['services'])) {
        mountDrift('compose', 'services or top-level secrets');
    }
    $manifests = services();
    $infrastructure = ['pgsql', 'redis'];
    if ($root === null) {
        foreach ($config['services'] as $app) {
            foreach ($app['volumes'] ?? [] as $mount) {
                if (($mount['type'] ?? null) === 'bind' && str_starts_with($mount['target'] ?? '', '/run/secrets/')
                    && str_starts_with($mount['source'] ?? '', '/')) {
                    $root = dirname($mount['source']);
                    break 2;
                }
            }
        }
    }
    if ($root === null || $root === '/' || ! str_starts_with($root, '/')) {
        mountDrift('compose', 'secrets directory');
    }
    $root = rtrim($root, '/');

    foreach ($config['services'] as $role => $app) {
        [$service, $process] = array_pad(explode('-', $role, 2), 2, '');
        if ((! isset($manifests[$service]['processes'][$process]) && ! in_array($role, $infrastructure, true))
            || array_key_exists('secrets', $app)) {
            mountDrift('compose', 'service secrets');
        }
        verifySecretMounts($app['volumes'] ?? [], $role, $service, $root);
        if ($role === 'redis') {
            continue;
        }

        $environment = $app['environment'] ?? [];
        foreach (array_keys($environment) as $name) {
            if (in_array($name, ['APP_KEY', 'DB_PASSWORD', 'POSTGRES_PASSWORD'], true) || str_ends_with($name, '_CREDENTIAL')) {
                mountDrift($role, 'environment');
            }
        }
        if ($role === 'pgsql') {
            if (($environment['POSTGRES_PASSWORD_FILE'] ?? null) !== '/run/secrets/pgsql/POSTGRES_PASSWORD') {
                mountDrift($role, 'POSTGRES_PASSWORD_FILE');
            }
        } elseif (($environment['EDUFY_RUNTIME_SECRET_FILES'] ?? null) !== '1'
            || ($environment['EDUFY_RUNTIME_SECRETS_DIR'] ?? null) !== '/run/secrets/'.$service) {
            mountDrift($role, 'runtime secret directory');
        }
    }
}

function mountProbe(array $command, string $service, string $item): string
{
    // Docker errors and probe output may contain arbitrary data. Emit only our diagnostic.
    $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (! is_resource($process)) {
        mountDrift($service, $item);
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $output === false) {
        mountDrift($service, $item);
    }

    return trim($output);
}

function verifyLiveSecretMount(string $container, string $service, string $root, string $kind): void
{
    $directory = $root.'/'.$service;
    if ($root === '/' || realpath($root) !== $root || realpath($directory) !== $directory || ! is_dir($directory)
        || ($kind === 'pgsql') !== ($service === 'pgsql') || $service === 'redis') {
        mountDrift($service, 'secrets directory');
    }
    $docker = getenv('EDUFY_DOCKER_BIN') ?: 'docker';
    $inspected = json_decode(mountProbe([$docker, 'inspect', '--type', 'container', '--format', '{{json .Mounts}}', $container], $service, 'inspect'), true);
    if (! is_array($inspected) || ! array_is_list($inspected)) {
        mountDrift($service, 'inspect');
    }
    $mounts = array_map(static fn (array $mount): array => [
        'type' => $mount['Type'] ?? null,
        'source' => $mount['Source'] ?? null,
        'target' => $mount['Destination'] ?? null,
        'read_only' => ($mount['RW'] ?? null) === false,
    ], $inspected);
    verifySecretMounts($mounts, $service, $service, $root, live: true);

    $fingerprint = <<<'PHP'
        $file = @fopen($argv[1], 'rb');
        if ($file === false) { exit(1); }
        $stat = fstat($file);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) { exit(1); }
        $hash = hash_init('sha256');
        hash_update_stream($hash, $file);
        echo $stat['ino'], ' ', hash_final($hash);
        PHP;
    $files = match ($kind) {
        'owner' => ['APP_KEY', 'DB_PASSWORD', 'wire.json'],
        'bff' => ['APP_KEY', 'wire.json'],
        'pgsql' => ['POSTGRES_PASSWORD'],
    };
    foreach ($files as $file) {
        $path = $directory.'/'.$file;
        if (is_link($path) || ! is_file($path)) {
            mountDrift($service, $file);
        }
        $host = mountProbe([PHP_BINARY, '-r', $fingerprint, '--', $path], $service, $file);
        $target = '/run/secrets/'.$service.'/'.$file;
        $probe = $kind === 'pgsql'
            ? ['sh', '-ec', 'test -f "$1"; exec 3< "$1"; stat -L -c "%i" /proc/self/fd/3; sha256sum <&3', 'secret-mount-check', $target]
            : ['php', '-r', $fingerprint, '--', $target];
        $user = $kind === 'pgsql' ? 'postgres' : '33:33';
        $guest = mountProbe([$docker, 'exec', '--user', $user, $container, ...$probe], $service, $file);
        if (! preg_match('/\A(\d+)\s+([a-f0-9]{64})(?:\s+-)?\z/', $guest, $parts)
            || $host !== $parts[1].' '.$parts[2]) {
            mountDrift($service, $file);
        }
    }
}

$options = getopt('', ['compose-json:', 'container:', 'service:', 'secrets-dir:', 'kind:']);
$root = $options['secrets-dir'] ?? (getenv('EDUFY_SECRETS_DIR') ?: null);
try {
    if (is_string($options['compose-json'] ?? null) && ! isset($options['container']) && ! isset($options['service'])) {
        $input = $options['compose-json'] === '-' ? stream_get_contents(STDIN) : @file_get_contents($options['compose-json']);
        $config = json_decode((string) $input, true, flags: JSON_THROW_ON_ERROR);
        verifySecretCompose($config, $root);
        echo "secret-mount-check: Compose directory mounts verified\n";
        exit(0);
    }

    $container = $options['container'] ?? '';
    $service = $options['service'] ?? '';
    $kind = $options['kind'] ?? match ($service) {
        'pgsql' => 'pgsql',
        'admin', 'student' => 'bff',
        default => 'owner',
    };
    if (! is_string($container) || ! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]*\z/', $container)
        || ! is_string($service) || ! preg_match('/\A[a-z][a-z0-9_]*\z/', $service) || ! is_string($root)
        || ! in_array($kind, ['owner', 'bff', 'pgsql'], true)) {
        fwrite(STDERR, "Usage: secret-mount-check.php --compose-json=<path> [--secrets-dir=<path>]\n"
            ."   or: secret-mount-check.php --container=<name> --service=<id> --secrets-dir=<path> [--kind=owner|bff|pgsql]\n");
        exit(64);
    }
    verifyLiveSecretMount($container, $service, $root, $kind);
    echo "secret-mount-check: {$service} directory mount and file fingerprints verified\n";
} catch (Throwable $error) {
    $message = $error->getMessage();
    fwrite(STDERR, ($error instanceof RuntimeException && str_starts_with($message, 'FAIL: ')
        ? $message : 'FAIL: secret mount check could not inspect the configuration')."\n");
    exit(1);
}
