#!/usr/bin/env bash
# Normalized compose.prod.yaml: application roles (image EDUFY_IMAGE) must be
# read-only with runtime tmpfs, cap_drop ALL, no-new-privileges, CPU/memory
# limits and a stop grace period. The queue command must list worker queues
# from apps/*/service.json. PostgreSQL and Redis data directories stay on
# volumes. Prints violated property names only; fake inputs are never printed.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

image='example.invalid/edufy:hardening-probe'
export EDUFY_IMAGE="$image"
export APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='
export DB_DATABASE='edufy_hardening'
export DB_USERNAME='edufy_hardening'
export DB_PASSWORD='disposable-hardening-only'

tmp="$(mktemp)"
err="${tmp}.err"
checker="${tmp}.php"
trap 'rm -f "$tmp" "$err" "$checker"' EXIT
if ! docker compose -f compose.prod.yaml config --format json >"$tmp" 2>"$err"; then
  echo compose.config
  exit 1
fi

cat >"$checker" <<'PHP'
<?php

declare(strict_types=1);

$configPath = $argv[1] ?? '';
$appImage = $argv[2] ?? '';
$root = $argv[3] ?? '';
$raw = file_get_contents($configPath);
$config = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($config) || !isset($config['services']) || !is_array($config['services'])) {
    echo "compose.config\n";
    exit(1);
}

/** @return list<string> */
function worker_queues(string $root): array
{
    $files = glob($root.'/apps/*/service.json') ?: [];
    sort($files, SORT_STRING);
    $queues = [];
    foreach ($files as $file) {
        $json = json_decode((string) file_get_contents($file), true);
        $list = is_array($json) ? ($json['processes']['worker']['queues'] ?? null) : null;
        if (!is_array($list)) {
            continue;
        }
        foreach ($list as $queue) {
            if (is_string($queue) && $queue !== '') {
                $queues[] = $queue;
            }
        }
    }

    return $queues;
}

/** @param list<string> $queues
 *  @return list<string>
 */
function expected_command(array $queues): array
{
    return [
        'php',
        'artisan',
        'queue:work',
        '--queue='.implode(',', $queues),
        '--max-jobs=1000',
        '--max-time=3600',
        '--memory=256',
        '--sleep=3',
        '--tries=3',
    ];
}

/** @return list<string> */
function tmpfs_targets(mixed $tmpfs): array
{
    if (is_string($tmpfs)) {
        $tmpfs = [$tmpfs];
    }
    if (!is_array($tmpfs)) {
        return [];
    }
    $paths = [];
    foreach ($tmpfs as $entry) {
        if (is_string($entry)) {
            $target = explode(':', $entry, 2)[0];
            $option = explode(':', $entry, 2)[1] ?? '';
            $ro = false;
            foreach (explode(',', $option) as $part) {
                if ($part === 'ro') {
                    $ro = true;
                }
            }
            if (!$ro) {
                $paths[] = $target;
            }
        } elseif (is_array($entry) && isset($entry['target']) && ($entry['read_only'] ?? false) !== true) {
            $paths[] = (string) $entry['target'];
        }
    }

    return $paths;
}

/** @return list<array{target:string,type:string,read_only:bool}> */
function volume_entries(mixed $volumes): array
{
    if (is_string($volumes)) {
        $volumes = [$volumes];
    }
    if (!is_array($volumes)) {
        return [];
    }
    $entries = [];
    foreach ($volumes as $volume) {
        if (is_string($volume)) {
            $parts = explode(':', $volume);
            $target = $parts[1] ?? $parts[0];
            $mode = $parts[2] ?? '';
            $entries[] = [
                'target' => $target,
                'type' => 'volume',
                'read_only' => str_contains($mode, 'ro'),
            ];
            continue;
        }
        if (!is_array($volume) || !isset($volume['target'])) {
            continue;
        }
        $entries[] = [
            'target' => (string) $volume['target'],
            'type' => (string) ($volume['type'] ?? 'volume'),
            'read_only' => ($volume['read_only'] ?? false) === true,
        ];
    }

    return $entries;
}

function bytes(mixed $value): ?int
{
    if (is_int($value)) {
        return $value;
    }
    if (is_string($value) && ctype_digit($value)) {
        return (int) $value;
    }
    if (is_string($value) && preg_match('/^(\d+)([KMG])$/', $value, $match) === 1) {
        $unit = ['K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3][$match[2]];

        return ((int) $match[1]) * $unit;
    }

    return null;
}

function cpus_are_one(mixed $value): bool
{
    if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
        return abs((float) $value - 1.0) < 0.001;
    }

    return false;
}

function grace_present(mixed $value): bool
{
    return $value !== null && $value !== '' && $value !== 0 && $value !== '0' && $value !== '0s';
}

/**
 * @param array<string,mixed> $services
 * @param list<string> $expectedCommand
 * @param array<string,string> $persistent
 * @return list<string>
 */
function violations(array $services, string $appImage, array $expectedCommand, array $persistent): array
{
    $out = [];
    $names = array_keys($services);
    sort($names, SORT_STRING);
    foreach ($names as $name) {
        $service = $services[$name];
        if (!is_array($service) || ($service['image'] ?? null) !== $appImage) {
            continue;
        }
        if (($service['read_only'] ?? false) !== true) {
            $out[] = $name.'.read_only';
        }
        $caps = $service['cap_drop'] ?? [];
        if (!is_array($caps) || !in_array('ALL', $caps, true)) {
            $out[] = $name.'.cap_drop';
        }
        $opts = $service['security_opt'] ?? [];
        if (!is_array($opts) || !in_array('no-new-privileges:true', $opts, true)) {
            $out[] = $name.'.security_opt';
        }
        $limits = $service['deploy']['resources']['limits'] ?? null;
        if (!is_array($limits) || !cpus_are_one($limits['cpus'] ?? null)) {
            $out[] = $name.'.cpus';
        }
        if (!is_array($limits) || bytes($limits['memory'] ?? null) !== 512 * 1024 * 1024) {
            $out[] = $name.'.memory';
        }
        if (!grace_present($service['stop_grace_period'] ?? null)) {
            $out[] = $name.'.stop_grace_period';
        }
        $tmpfs = tmpfs_targets($service['tmpfs'] ?? null);
        if (!in_array('/tmp', $tmpfs, true)) {
            $out[] = $name.'.tmpfs./tmp';
        }
        if (!in_array('/var/www/html/storage/framework', $tmpfs, true)) {
            $out[] = $name.'.tmpfs.storage/framework';
        }
        $storage = false;
        foreach (volume_entries($service['volumes'] ?? null) as $volume) {
            if ($volume['target'] === '/var/www/html/storage' && !$volume['read_only'] && $volume['type'] !== 'tmpfs') {
                $storage = true;
            }
        }
        if (!$storage) {
            $out[] = $name.'.volumes.storage';
        }
        if ($name === 'queue') {
            $command = $service['command'] ?? null;
            $list = is_string($command) ? preg_split('/\s+/', trim($command)) : (is_array($command) ? array_values($command) : []);
            if ($list !== $expectedCommand) {
                $out[] = 'queue.command';
            }
        }
    }
    if (!isset($services['queue']) || !is_array($services['queue']) || ($services['queue']['image'] ?? null) !== $appImage) {
        $out[] = 'queue.command';
    }
    foreach ($persistent as $name => $path) {
        $service = $services[$name] ?? null;
        if (!is_array($service)) {
            $out[] = $name.'.service';
            continue;
        }
        if (in_array($path, tmpfs_targets($service['tmpfs'] ?? null), true)) {
            $out[] = $name.'.tmpfs';
        }
        $kept = false;
        foreach (volume_entries($service['volumes'] ?? null) as $volume) {
            if ($volume['target'] === $path && !$volume['read_only'] && in_array($volume['type'], ['volume', 'bind'], true)) {
                $kept = true;
            }
        }
        if (!$kept) {
            $out[] = $name.'.volumes';
        }
    }
    $out = array_values(array_unique($out));
    sort($out, SORT_STRING);

    return $out;
}

/** @return array<string,mixed> */
function hardened_role(string $image): array
{
    return [
        'image' => $image,
        'read_only' => true,
        'cap_drop' => ['ALL'],
        'security_opt' => ['no-new-privileges:true'],
        'stop_grace_period' => '1m30s',
        'tmpfs' => ['/tmp:mode=1777', '/var/www/html/storage/framework:mode=1777'],
        'volumes' => [['type' => 'volume', 'target' => '/var/www/html/storage']],
        'deploy' => ['resources' => ['limits' => ['cpus' => 1, 'memory' => '536870912']]],
    ];
}

$queues = worker_queues($root);
$expected = expected_command($queues);
$persistent = [
    'pgsql' => '/var/lib/postgresql/data',
    'redis' => '/data',
];
$fixtureImage = 'example.invalid/edufy:fixture';
$goodQueue = hardened_role($fixtureImage);
$goodQueue['command'] = $expected;
$good = violations([
    'app' => hardened_role($fixtureImage),
    'queue' => $goodQueue,
    'scheduler' => hardened_role($fixtureImage),
    'pgsql' => ['image' => 'postgres', 'volumes' => [['type' => 'volume', 'target' => '/var/lib/postgresql/data']]],
    'redis' => ['image' => 'redis', 'volumes' => [['type' => 'volume', 'target' => '/data']]],
], $fixtureImage, $expected, $persistent);
$bad = violations([
    'app' => ['image' => $fixtureImage],
    'queue' => ['image' => $fixtureImage, 'command' => ['php', 'artisan', 'queue:work']],
    'pgsql' => ['image' => 'postgres', 'tmpfs' => ['/var/lib/postgresql/data']],
    'redis' => ['image' => 'redis', 'volumes' => [['type' => 'volume', 'target' => '/data']]],
], $fixtureImage, $expected, $persistent);
$expectBad = [];
foreach (['app', 'queue'] as $name) {
    foreach (['read_only', 'cap_drop', 'security_opt', 'cpus', 'memory', 'stop_grace_period', 'tmpfs./tmp', 'tmpfs.storage/framework', 'volumes.storage'] as $prop) {
        $expectBad[] = $name.'.'.$prop;
    }
}
$expectBad[] = 'queue.command';
$expectBad[] = 'pgsql.tmpfs';
$expectBad[] = 'pgsql.volumes';
sort($expectBad, SORT_STRING);
if ($good !== [] || $bad !== $expectBad) {
    echo "checker.negative\n";
    exit(1);
}

$found = violations($config['services'], $appImage, $expected, $persistent);
if ($found !== []) {
    echo implode("\n", $found), "\n";
    exit(1);
}
exit(0);
PHP
php8.4 "$checker" "$tmp" "$image" "$ROOT"
