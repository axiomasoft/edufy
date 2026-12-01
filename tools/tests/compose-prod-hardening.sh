#!/usr/bin/env bash
# Check the normalized production role matrix and report property names only.
# Source tasks can set EDUFY_COMPOSE_RENDER_TMP=1 before the canonical files are regenerated.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
php_bin="${EDUFY_PHP_BINARY:-php}"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
compose_file=compose.prod.yaml
files_compose_file=compose.prod.files.yaml
if [[ ${EDUFY_COMPOSE_RENDER_TMP:-0} == 1 ]]; then
  compose_file="$tmp/compose.prod.yaml"
  files_compose_file="$tmp/compose.prod.files.yaml"
  "$php_bin" tools/bin/compose-prod --write "$compose_file"
  "$php_bin" tools/bin/compose-prod --write "$files_compose_file" --files
else
  "$php_bin" tools/bin/compose-prod --check
  "$php_bin" tools/bin/compose-prod --check --files
fi

if grep -Eq 'COMPOSE_PARALLEL_LIMIT[[:space:]]*:?=[[:space:]]*1([[:space:]]|$)' docker/Makefile ||
   ! grep -Fxq 'COMPOSE_PARALLEL_LIMIT ?= 4' docker/Makefile ||
   ! grep -Fq 'run --rm --pull=never --network=none --user 0:0 --entrypoint php' docker/Makefile ||
   ! grep -Fq '/usr/local/lib/edufy/init-storage.php' docker/Makefile; then
  echo 'compose-prod-hardening: invalid rollout parallelism or initializer invocation' >&2
  exit 1
fi

unset COMPOSE_PROFILES ADMIN_CACHE_STORE ADMIN_SESSION_DRIVER STUDENT_CACHE_STORE STUDENT_SESSION_DRIVER REDIS_MAXMEMORY SESSION_SECURE_COOKIE TRUSTED_PROXY
export DB_DATABASE=edufy_hardening DB_USERNAME=bootstrap DB_PASSWORD=bootstrap-probe
for manifest in apps/*/service.json; do
  id="${manifest#apps/}"
  id="${id%/service.json}"
  prefix="EDUFY_${id^^}"
  export "${prefix}_IMAGE=example.invalid/edufy/$id@sha256:$(printf '%064d' 1)" \
    "${prefix}_APP_KEY=key-$id" "${prefix}_DB_PASSWORD=password-$id"
  unset "${prefix}_DB_USERNAME"
done
export EDUFY_SCHOOL_DB_USERNAME=school_migrator
export GOVERNMENT_SCHOOL_URL=https://school.example.invalid GOVERNMENT_SCHOOL_CREDENTIAL=government-school-probe
export GOVERNMENT_SCHOOL_CREDENTIAL_SHA256="$(printf %s school-to-government-probe | sha256sum | cut -d' ' -f1)"
export IDENTITY_SCHOOL_CREDENTIAL_SHA256="$(printf %s school-to-identity-probe | sha256sum | cut -d' ' -f1)"
export GOVERNMENT_COMMERCE_CREDENTIAL=unconsumed-owner-probe SCHOOL_FILES_CREDENTIAL=school-files-probe
export FILES_WIRE_SCHOOL_CREDENTIAL=files-school-probe MESSENGER_CONTENT_CREDENTIAL=messenger-content-probe
export STUDENT_AI_SERVICE_CREDENTIAL=student-ai-probe STUDENT_IDENTITY_SERVICE_CREDENTIAL=student-identity-probe
export ADMIN_IDENTITY_SERVICE_CREDENTIAL=unconsumed-admin-probe
export AI_PLATFORM_URL=https://platform.example.invalid
unset AI_PLATFORM_ACK_DIRECTORY_URL
for caller in AI SCHOOL GOVERNMENT NOTIFICATIONS COMMUNITY; do
  credential="${caller,,}-ack-directory-probe"
  hash="$(printf '%s' "$credential" | sha256sum)"
  export "${caller}_PLATFORM_ACK_DIRECTORY_CREDENTIAL=$credential" \
    "PLATFORM_${caller}_ACK_DIRECTORY_CREDENTIAL_SHA256=${hash%% *}"
done
export REVERB_ALLOWED_ORIGINS=student.example.invalid,admin.example.invalid
export VAULTER_COLLAB_JWT_KEYS=jwt-key-probe VAULTER_COLLAB_WEBHOOK_SECRET=collab-webhook-probe
for image in FILES_EXCHANGE VAULTER_COLLAB_HUB VAULTER_SHEETS_RUNTIME VAULTER_SHEETS_REALTIME; do
  export "EDUFY_${image}_IMAGE=example.invalid/edufy/${image,,}@sha256:$(printf '%064d' 1)"
done

export EDUFY_SECRETS_DIR="$tmp/secrets"
compose=(docker compose --env-file /dev/null -f "$compose_file")
if ! "${compose[@]}" config --format json >"$tmp/default.json" 2>"$tmp/error" ||
   ! "${compose[@]}" --profile realtime config --format json >"$tmp/realtime.json" 2>"$tmp/error"; then
  echo compose.config
  exit 1
fi

# Both credential modes must retain the same process, health and resource model.
for profile in default realtime; do
  options=()
  if [ "$profile" = realtime ]; then options+=(--profile realtime); fi
  docker compose --env-file /dev/null -f "$files_compose_file" "${options[@]}" config --format json >"$tmp/$profile-files.json"
done
python3 - "$tmp" "$php_bin" <<'PYTHON'
import copy, json, pathlib, subprocess, sys
root = pathlib.Path(sys.argv[1])
vaulter_mounts = {
    'vaulter-collab-hub': 'VAULTER_COLLAB_WEBHOOK_SECRET',
    'vaulter-sheets-runtime': 'SHEETS_RUNTIME_TOKEN',
    'vaulter-sheets-realtime': 'SHEETS_REALTIME_OWNER_TOKEN',
}
for profile in ['default', 'realtime']:
    traditional = json.loads((root / (profile + '.json')).read_bytes())
    mounted = json.loads((root / (profile + '-files.json')).read_bytes())
    for role, app in mounted['services'].items():
        mounts = [mount for mount in app['volumes'] if mount['type'] == 'bind']
        env = app['environment'] if 'environment' in app else {}
        other = traditional['services'][role].get('environment', {})
        if role == 'redis':
            assert not mounts
            continue
        service = role.split('-')[0]
        if role in vaulter_mounts:
            secret = vaulter_mounts[role]
            assert len(mounts) == 1 and mounts[0]['target'] == '/run/secrets/files/' + secret, role
            assert mounts[0]['source'] == str(root / 'secrets' / 'files' / secret), role
            assert mounts[0]['read_only'] and not mounts[0]['bind']['create_host_path'], role
            assert app['read_only'] and app['cap_drop'] == ['ALL'], role
            assert 'no-new-privileges:true' in app['security_opt'], role
            assert secret not in env, role
            continue
        if service == 'files':
            original = traditional['services'][role]
            for mount in [volume for volume in original['volumes'] if volume['type'] == 'bind']:
                assert mount['read_only'] and mount['target'].startswith('/run/secrets/files/'), role
                original['volumes'].remove(mount)
            for key in ('VAULTER_COLLAB_JWT_KEYS', 'VAULTER_COLLAB_WEBHOOK_SECRET'):
                assert key not in env, role
                del other[key]
        if service == 'community':
            original_mounts = [mount for mount in traditional['services'][role]['volumes'] if mount['type'] == 'bind']
            assert len(mounts) == 1 and mounts == original_mounts, role
            assert env == other, role
            continue
        if role == 'pgsql':
            assert env.pop('POSTGRES_PASSWORD_FILE') == '/run/secrets/pgsql/POSTGRES_PASSWORD'
            del other['POSTGRES_PASSWORD']
        else:
            if 'DB_PASSWORD' in other:
                del other['DB_PASSWORD']
            del other['APP_KEY']
            credentials = {key for key in other if key.endswith('_CREDENTIAL')}
            for key in credentials:
                del other[key]
            assert set(filter(None, env.pop('EDUFY_WIRE_CREDENTIAL_NAMES', '').split(','))) == credentials, role
            assert env.pop('EDUFY_RUNTIME_SECRET_FILES') == '1'
            assert env.pop('EDUFY_RUNTIME_SECRETS_DIR') == '/run/secrets/' + service
        assert len(mounts) == 1, role
        app['volumes'].remove(mounts[0])
    # Compose preserves x-* generator anchors as informational metadata.
    for model in (mounted, traditional):
        for key in list(model):
            if key.startswith('x-'):
                del model[key]
    assert mounted == traditional, [k for k in mounted if mounted[k] != traditional.get(k)]

for profile in ('default', 'realtime'):
    model = json.loads((root / (profile + '-files.json')).read_bytes())
    # Vaulter sidecars use the separately verified individual Files secret mounts above.
    for role in vaulter_mounts:
        del model['services'][role]
    chassis = root / (profile + '-files-chassis.json')
    chassis.write_text(json.dumps(model))
    subprocess.run([sys.argv[2], 'tools/bin/lib/secret-mount-check.php', f'--compose-json={chassis}'], check=True)

model = json.loads((root / 'default-files-chassis.json').read_bytes())
fixture = root / 'invalid-files.json'
for case in ('legacy', 'writable', 'missing', 'create', 'file', 'root', 'release', 'foreign'):
    mutated = copy.deepcopy(model)
    volumes = mutated['services']['school-http']['volumes']
    mount = next(mount for mount in volumes if mount['type'] == 'bind')
    if case == 'legacy':
        mutated['secrets'] = {'app_key': {'file': mount['source'] + '/APP_KEY'}}
    elif case == 'writable':
        mount['read_only'] = False
    elif case == 'missing':
        volumes.remove(mount)
    elif case == 'create':
        mount['bind']['create_host_path'] = True
    elif case == 'file':
        volumes.append({**mount, 'target': '/run/secrets/school/APP_KEY', 'source': mount['source'] + '/APP_KEY'})
    else:
        source = root / 'secrets' / {'root': '', 'release': 'release', 'foreign': 'student'}[case]
        volumes.append({**mount, 'target': '/other', 'source': str(source)})
    fixture.write_text(json.dumps(mutated))
    argv = [sys.argv[2], 'tools/bin/lib/secret-mount-check.php', f'--compose-json={fixture}']
    result = subprocess.run(argv, capture_output=True)
    assert result.returncode == 1 and b'secret mount drift' in result.stderr, case
print('compose-prod-hardening: rejected eight invalid secret mount models')
PYTHON

"$php_bin" /dev/stdin "$ROOT" "$tmp" <<'PHP'
<?php

declare(strict_types=1);

use function EdufyTools\readJson;
use function EdufyTools\services;

require $argv[1].'/tools/bin/lib/workspace.php';

function mountedVolume(array $role, string $volume, string $target, bool $nocopy = false): bool
{
    $mounts = array_values(array_filter($role['volumes'] ?? [], static fn (array $mount): bool => ($mount['type'] ?? null) === 'volume'));
    $mount = $mounts[0] ?? [];

    return count($mounts) === 1 && ($mount['type'] ?? null) === 'volume'
        && ($mount['source'] ?? null) === $volume && ($mount['target'] ?? null) === $target
        && ($mount['read_only'] ?? false) === false
        && ($nocopy ? ($mount['volume']['nocopy'] ?? null) === true : ! array_key_exists('nocopy', $mount['volume'] ?? []));
}

function healthcheck(array $role, array $test, string $interval, int $retries, string $start): bool
{
    $health = $role['healthcheck'] ?? [];
    return ($health['test'] ?? null) === $test && ($health['timeout'] ?? null) === '5s'
        && ($health['interval'] ?? null) === $interval && ($health['retries'] ?? null) === $retries
        && ($health['start_period'] ?? null) === $start && ! ($health['disable'] ?? false);
}

function expectedWireEnv(string $id, array $manifest): array
{
    $owners = array_unique(array_map(static fn ($op) => explode('.', $op, 2)[0], $manifest['consumes']['http']));
    if ($id === 'student') {
        $owners[] = 'ai';
    }
    $expected = $id === 'government' ? ['GOVERNMENT_AI_CREDENTIAL_SHA256'] : [];
    if (in_array($id, ['government', 'identity'], true)) {
        $expected[] = strtoupper($id).'_SCHOOL_CREDENTIAL_SHA256';
    }
    foreach ($owners as $owner) {
        $prefix = strtoupper(($id === 'files' ? 'files_wire' : $id).'_'.$owner);
        $expected[] = $prefix.'_URL';
        $expected[] = $prefix.($manifest['kind'] === 'bff' ? '_SERVICE_CREDENTIAL' : '_CREDENTIAL');
    }
    if ($id === 'community') {
        array_push($expected, 'MESSENGER_CONTENT_URL', 'MESSENGER_CONTENT_CREDENTIAL');
    }
    if (in_array($id, ['ai', 'community', 'government', 'notifications', 'school'], true)) {
        $expected[] = strtoupper($id).'_PLATFORM_ACK_DIRECTORY_URL';
    }

    return $expected;
}

function violations(array $config, array $expected): array
{
    $actual = $config['services'];
    $errors = [];
    $check = static function (bool $ok, string $property) use (&$errors): void {
        if (! $ok) {
            $errors[] = $property;
        }
    };
    $budget = readJson(\EdufyTools\root().'/architecture/manifests/resource-budgets.json');
    $httpAllocations = [];
    foreach ($budget['process_allocations'] as $allocation) {
        if ($allocation['process'] === 'http') {
            $httpAllocations[$allocation['runtime']] = $allocation;
        }
    }
    $volumes = ['pgsql_data', 'redis_data'];
    foreach ($expected as $name => [$id, $role, $manifest]) {
        $app = $actual[$name] ?? null;
        if ($app === null) {
            $errors[] = "$name.service";
            continue;
        }
        $env = $app['environment'] ?? [];
        $prefix = 'EDUFY_'.strtoupper($id);
        $image = $name === 'files-worker' ? 'EDUFY_FILES_EXCHANGE_IMAGE' : $prefix.'_IMAGE';
        $check(($app['image'] ?? null) === getenv($image), "$name.image");
        $check(($app['pull_policy'] ?? null) === 'never', "$name.pull_policy");
        $check($id === 'community' ? ! array_key_exists('APP_KEY', $env)
            : ($env['APP_KEY'] ?? null) === getenv($prefix.'_APP_KEY'), "$name.APP_KEY");
        $wire = expectedWireEnv($id, $manifest);
        $mountedCredentials = [
            'COMMUNITY_REVERB_APP_ID_CREDENTIAL', 'COMMUNITY_REVERB_APP_KEY_CREDENTIAL', 'COMMUNITY_REVERB_APP_SECRET_CREDENTIAL',
            'COMMUNITY_PLATFORM_ACK_DIRECTORY_CREDENTIAL',
        ];
        foreach ($wire as $key) {
            if ($id === 'community' && str_ends_with($key, '_CREDENTIAL')) {
                $mountedCredentials[] = $key;
                $check(! array_key_exists($key, $env), "$name.$key");
                continue;
            }
            $value = getenv($key) ?: '';
            if ($value === '' && str_ends_with($key, '_ACK_DIRECTORY_URL')) {
                $value = getenv(str_replace('_ACK_DIRECTORY_URL', '_URL', $key)) ?: '';
            }
            $check(($env[$key] ?? null) === $value, "$name.$key");
        }
        foreach (['REVERB_APP_SECRET', 'COMMUNITY_REVERB_APP_SECRET_CREDENTIAL'] as $secret) {
            $check(! array_key_exists($secret, $env), "$name.$secret");
        }
        if ($id === 'community') {
            $check(($env['EDUFY_RUNTIME_SECRET_FILES'] ?? null) === '1', "$name.secret_files");
            $check(($env['EDUFY_RUNTIME_SECRETS_DIR'] ?? null) === '/run/secrets/community', "$name.secret_directory");
            $check(($env['REVERB_ALLOWED_ORIGINS'] ?? null) === getenv('REVERB_ALLOWED_ORIGINS'), "$name.allowed_origins");
            $actualCredentials = explode(',', $env['EDUFY_WIRE_CREDENTIAL_NAMES'] ?? '');
            sort($mountedCredentials);
            sort($actualCredentials);
            $check($actualCredentials === $mountedCredentials, "$name.file_credentials");
        }
        foreach (['GOVERNMENT_SCHOOL_CREDENTIAL', 'GOVERNMENT_COMMERCE_CREDENTIAL', 'SCHOOL_FILES_CREDENTIAL',
            'FILES_WIRE_SCHOOL_CREDENTIAL', 'STUDENT_AI_SERVICE_CREDENTIAL', 'ADMIN_IDENTITY_SERVICE_CREDENTIAL',
            'GOVERNMENT_AI_CREDENTIAL_SHA256', 'GOVERNMENT_SCHOOL_CREDENTIAL_SHA256', 'IDENTITY_SCHOOL_CREDENTIAL_SHA256'] as $key) {
            if (! in_array($key, $wire, true)) {
                $check(! array_key_exists($key, $env), "$name.$key");
            }
        }
        $check(mountedVolume($app, $id.'_storage', '/var/www/html/storage', true), "$name.volumes.storage");
        $volumes[] = $id.'_storage';
        $deps = ['redis'];
        $schema = $manifest['db']['schema'];
        if ($manifest['kind'] === 'bff') {
            $check(array_filter(array_keys($env), static fn ($key) => str_starts_with($key, 'DB_')) === [], "$name.DB");
            $check(($env['CACHE_STORE'] ?? null) === 'redis', "$name.CACHE_STORE");
            $check(($env['SESSION_DRIVER'] ?? null) === 'redis', "$name.SESSION_DRIVER");
            $check(! array_key_exists('SESSION_FILES', $env), "$name.SESSION_FILES");
        } else {
            $deps[] = 'pgsql';
            foreach (['DB_CONNECTION' => 'pgsql', 'DB_HOST' => 'pgsql', 'DB_PORT' => '5432', 'DB_DATABASE' => getenv('DB_DATABASE'),
                'DB_SCHEMA' => $schema, 'DB_USERNAME' => $schema.'_runtime', 'DB_PASSWORD' => getenv($prefix.'_DB_PASSWORD')] as $key => $value) {
                $check($id === 'community' && $key === 'DB_PASSWORD' ? ! array_key_exists($key, $env)
                    : ($env[$key] ?? null) === $value, "$name.$key");
            }
        }
        $dependencies = $app['depends_on'] ?? [];
        $check(count($dependencies) === count($deps), "$name.depends_on");
        foreach ($deps as $dependency) {
            $check(($dependencies[$dependency]['condition'] ?? null) === 'service_healthy', "$name.depends_on.$dependency");
        }
        foreach (['APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'AUTORUN_ENABLED' => 'false',
            'LOG_CHANNEL' => 'json', 'EDUFY_PROCESS_ROLE' => $role, 'SESSION_SECURE_COOKIE' => 'null', 'TRUSTED_PROXY' => 'local'] as $key => $value) {
            $check(($env[$key] ?? null) === $value, "$name.$key");
        }
        $check(($app['read_only'] ?? null) === true, "$name.read_only");
        $check(in_array('ALL', $app['cap_drop'] ?? [], true), "$name.cap_drop");
        $check(in_array('no-new-privileges:true', $app['security_opt'] ?? [], true), "$name.security_opt");
        $check(($app['stop_signal'] ?? null) === ($role === 'http' ? 'SIGQUIT' : 'SIGTERM'), "$name.stop_signal");
        $check(in_array($app['stop_grace_period'] ?? null, ['1m30s', '90s'], true), "$name.stop_grace_period");
        $limits = $app['deploy']['resources']['limits'] ?? [];
        $check((float) ($limits['cpus'] ?? 0) === 1.0, "$name.cpus");
        $containerMemoryMb = 512;
        if ($role === 'http') {
            $children = $httpAllocations[$id]['max_concurrent_processes'] ?? 0;
            $phpMemoryMb = $httpAllocations[$id]['php_memory_mb'] ?? 0;
            $containerMemoryMb = (int) ceil(($children * $phpMemoryMb + 256) / 64) * 64;
            $check($children > 0 && ($env['PHP_FPM_PM_MAX_CHILDREN'] ?? null) === (string) $children, "$name.http_process_budget");
            $check($phpMemoryMb > 0 && ($env['PHP_MEMORY_LIMIT'] ?? null) === $phpMemoryMb.'M', "$name.PHP_MEMORY_LIMIT");
            $check($containerMemoryMb === (in_array($id, ['school', 'content'], true) ? 768 : 512), "$name.manifest_memory");
        } elseif ($role === 'worker' || $role === 'scheduler') {
            $check(($env['PHP_MEMORY_LIMIT'] ?? null) === '256M', "$name.PHP_MEMORY_LIMIT");
        }
        $check(in_array((string) ($limits['memory'] ?? ''), [(string) ($containerMemoryMb * 1048576), $containerMemoryMb.'M'], true), "$name.memory");
        foreach (['/tmp', '/var/www/html/storage/framework'] as $path) {
            $check(in_array($path.':mode=1777', (array) ($app['tmpfs'] ?? []), true), "$name.tmpfs.$path");
        }
        if ($role === 'http') {
            $check(($env['HEALTHCHECK_PATH'] ?? null) === '/up', "$name.supervisor_healthcheck");
            $check(in_array('/run:exec,mode=0755,uid=33,gid=33', $app['tmpfs'] ?? [], true), "$name.tmpfs./run");
            $check(healthcheck($app, ['CMD-SHELL', 'curl -fsS http://127.0.0.1:8080/up >/dev/null || exit 1'], '5s', 12, '20s'), "$name.healthcheck");
        } elseif ($role === 'worker') {
            $check(($app['command'] ?? null) === ['php', 'artisan', 'queue:work', '--queue='.implode(',', $manifest['processes']['worker']['queues']),
                '--max-jobs=1000', '--max-time=3600', '--memory=256', '--sleep=3', '--tries=3'], "$name.command");
            $check(healthcheck($app, ['CMD', 'php', 'artisan', 'runtime:progress-check', 'worker', '--max-age=180'], '15s', 3, '30s'), "$name.healthcheck");
        } elseif ($role === 'scheduler') {
            $check(($app['entrypoint'] ?? null) === ['/usr/local/bin/docker-php-serversideup-entrypoint'], "$name.entrypoint");
            $check(($app['command'] ?? null) === ['php', 'artisan', 'schedule:work'], "$name.command");
            $check(healthcheck($app, ['CMD', 'php', 'artisan', 'runtime:progress-check', 'scheduler', '--max-age=150'], '30s', 3, '1m30s')
                || healthcheck($app, ['CMD', 'php', 'artisan', 'runtime:progress-check', 'scheduler', '--max-age=150'], '30s', 3, '90s'), "$name.healthcheck");
        } else {
            $check(($app['profiles'] ?? null) === ['realtime'], "$name.profiles");
            $check(($app['restart'] ?? null) === 'unless-stopped', "$name.restart");
            $check(healthcheck($app, ['CMD-SHELL', 'curl -fsS http://127.0.0.1:8081/up >/dev/null || exit 1'], '5s', 12, '20s'), "$name.healthcheck");
            $check(($app['command'] ?? null) === ['php', 'artisan', 'reverb:start', '--host=0.0.0.0', '--port=8081', '--no-interaction'], "$name.command");
            $check(($app['expose'] ?? null) === ['8081'] && empty($app['ports']), "$name.port");
        }
    }
    $infra = [
        'pgsql' => ['/var/lib/postgresql', 'pgvector/pgvector:pg19@sha256:89879f41d564f67b0c1462a491d16fcbc6de39ac10db17e7a4bba2138a5e0ba5'],
        'redis' => ['/data', 'redis:7-alpine@sha256:6ab0b6e7381779332f97b8ca76193e45b0756f38d4c0dcda72dbb3c32061ab99'],
    ];
    foreach ($infra as $name => [$target, $image]) {
        $app = $actual[$name] ?? [];
        $check(($app['image'] ?? null) === $image, "$name.image");
        $check(mountedVolume($app, $name.'_data', $target), "$name.volumes");
        $check(empty($app['tmpfs']), "$name.tmpfs");
    }
    $check(($actual['redis']['command'] ?? null) === ['redis-server', '--appendonly', 'yes', '--appendfsync',
        'everysec', '--maxmemory', '512mb', '--maxmemory-policy', 'noeviction'], 'redis.command');
    foreach (['ai', 'school', 'government', 'notifications', 'community'] as $caller) {
        $credential = strtoupper($caller).'_PLATFORM_ACK_DIRECTORY_CREDENTIAL';
        $hash = 'PLATFORM_'.strtoupper($caller).'_ACK_DIRECTORY_CREDENTIAL_SHA256';
        foreach ($actual as $name => $app) {
            $env = $app['environment'] ?? [];
            $owner = $expected[$name][0] ?? null;
            $check($owner === $caller && $caller !== 'community' ? ($env[$credential] ?? null) === getenv($credential) : ! array_key_exists($credential, $env), "$name.$credential");
            $check($owner === 'platform' ? ($env[$hash] ?? null) === getenv($hash) : ! array_key_exists($hash, $env), "$name.$hash");
        }
    }
    $sidecars = array_fill_keys(['vaulter-collab-hub', 'vaulter-sheets-runtime', 'vaulter-sheets-realtime'], true);
    foreach (array_diff_key($actual, $expected, $infra, $sidecars) as $name => $_) {
        $errors[] = "$name.unexpected";
    }
    $declared = array_keys($config['volumes'] ?? []);
    $check(array_diff($declared, $volumes) === [] && array_diff($volumes, $declared) === [], 'volumes');

    return $errors;
}

$iniPath = $argv[1].'/docker/php/php.ini';
$ini = parse_ini_file($iniPath, scanner_mode: INI_SCANNER_TYPED);
if (str_contains(file_get_contents($iniPath), '1G')) {
    echo "php.ini.memory_limit\n";
    exit(1);
}
foreach (['memory_limit' => '256M', 'opcache.file_cache_read_only' => 1,
    'opcache.file_cache' => '/var/cache/php-opcache', 'opcache.validate_timestamps' => 0] as $key => $value) {
    if (($ini[$key] ?? null) !== $value) {
        echo "php.ini.$key\n";
        exit(1);
    }
}
$dockerfile = file_get_contents($argv[1].'/docker/app.Dockerfile');
foreach ([
    'COPY --chmod=644 docker/php/php.ini /usr/local/etc/php/conf.d/zzzz-edufy.ini',
    'RUN sed -i \'s/^memory_limit = 256M$/memory_limit = ${PHP_MEMORY_LIMIT:-256M}/\' /usr/local/etc/php/conf.d/zzzz-edufy.ini',
    '/usr/local/lib/edufy/warm-opcache.php',
    'chmod -R a=rX /var/cache/php-opcache',
] as $directive) {
    if (! str_contains($dockerfile, $directive)) {
        echo "app.Dockerfile: missing $directive\n";
        exit(1);
    }
}

$expected = $profiled = [];
$counts = ['http' => 0, 'worker' => 0, 'scheduler' => 0, 'realtime' => 0, 'console' => 0];
foreach (services() as $id => $manifest) {
    foreach ($manifest['processes'] as $role => $_) {
        $counts[$role]++;
        if ($role === 'realtime') {
            $profiled[$id.'-'.$role] = [$id, $role, $manifest];
        } elseif ($role !== 'console') {
            $expected[$id.'-'.$role] = [$id, $role, $manifest];
        }
    }
}
if ($counts !== ['http' => 14, 'worker' => 12, 'scheduler' => 12, 'realtime' => 1, 'console' => 14]
    || ! isset($expected['public-scheduler']) || array_keys($profiled) !== ['community-realtime']) {
    echo "manifests.role_matrix\n";
    exit(1);
}
$config = readJson($argv[2].'/default.json');
$realtime = readJson($argv[2].'/realtime.json');
$errors = array_unique(array_merge(violations($config, $expected), violations($realtime, $expected + $profiled)));
if ($errors !== []) {
    echo implode("\n", $errors), "\n";
    exit(1);
}

// Exercise the same checker on independently mutated copies of the rendered model.
$negative = [
    'admin-http.http_process_budget' => static function (array &$s): void { unset($s['admin-http']['environment']['PHP_FPM_PM_MAX_CHILDREN']); },
    'student-http.PHP_MEMORY_LIMIT' => static function (array &$s): void { $s['student-http']['environment']['PHP_MEMORY_LIMIT'] = '256M'; },
    'school-http.memory' => static function (array &$s): void { $s['school-http']['deploy']['resources']['limits']['memory'] = '512M'; },
    'content-http.memory' => static function (array &$s): void { $s['content-http']['deploy']['resources']['limits']['memory'] = '512M'; },
    'school-worker.PHP_MEMORY_LIMIT' => static function (array &$s): void { unset($s['school-worker']['environment']['PHP_MEMORY_LIMIT']); },
    'school-scheduler.TRUSTED_PROXY' => static function (array &$s): void { $s['school-scheduler']['environment']['TRUSTED_PROXY'] = '*'; },
    'school-http.image' => static function (array &$s): void { $s['school-http']['image'] = $s['identity-http']['image']; },
    'school-worker.command' => static function (array &$s): void { $s['school-worker']['command'][3] .= ',identity'; },
    'school-scheduler.DB_USERNAME' => static function (array &$s): void { $s['school-scheduler']['environment']['DB_USERNAME'] = 'school_migrator'; },
    'government-worker.GOVERNMENT_SCHOOL_CREDENTIAL' => static function (array &$s): void { unset($s['government-worker']['environment']['GOVERNMENT_SCHOOL_CREDENTIAL']); },
    'government-scheduler.GOVERNMENT_COMMERCE_CREDENTIAL' => static function (array &$s): void { $s['government-scheduler']['environment']['GOVERNMENT_COMMERCE_CREDENTIAL'] = 'foreign'; },
    'ai-http.AI_PLATFORM_ACK_DIRECTORY_CREDENTIAL' => static function (array &$s): void { unset($s['ai-http']['environment']['AI_PLATFORM_ACK_DIRECTORY_CREDENTIAL']); },
    'platform-http.PLATFORM_AI_ACK_DIRECTORY_CREDENTIAL_SHA256' => static function (array &$s): void { unset($s['platform-http']['environment']['PLATFORM_AI_ACK_DIRECTORY_CREDENTIAL_SHA256']); },
    'pgsql.PLATFORM_AI_ACK_DIRECTORY_CREDENTIAL_SHA256' => static function (array &$s): void { $s['pgsql']['environment']['PLATFORM_AI_ACK_DIRECTORY_CREDENTIAL_SHA256'] = getenv('PLATFORM_AI_ACK_DIRECTORY_CREDENTIAL_SHA256'); },
    'student-scheduler.unexpected' => static function (array &$s): void { $s['student-scheduler'] = []; },
    'ai-scheduler.service' => static function (array &$s): void { unset($s['ai-scheduler']); },
    'student-http.DB' => static function (array &$s): void { $s['student-http']['environment']['DB_PASSWORD'] = 'foreign'; },
    'school-worker.read_only' => static function (array &$s): void { unset($s['school-worker']['read_only']); },
    'school-http.tmpfs./run' => static function (array &$s): void { $s['school-http']['tmpfs'] = ['/run:mode=0755,uid=33,gid=33']; },
    'school-http.stop_signal' => static function (array &$s): void { $s['school-http']['stop_signal'] = 'SIGTERM'; },
    'school-worker.stop_signal' => static function (array &$s): void { $s['school-worker']['stop_signal'] = 'SIGQUIT'; },
    'school-scheduler.volumes.storage' => static function (array &$s): void { unset($s['school-scheduler']['volumes'][0]['volume']['nocopy']); },
    'student-http.REVERB_APP_SECRET' => static function (array &$s): void { $s['student-http']['environment']['REVERB_APP_SECRET'] = 'foreign'; },
    'community-realtime.command' => static function (array &$s): void { $s['community-realtime']['command'][2] = 'queue:work'; },
    'community-realtime.healthcheck' => static function (array &$s): void { $s['community-realtime']['healthcheck']['disable'] = true; },
    'community-realtime.cap_drop' => static function (array &$s): void { $s['community-realtime']['cap_drop'] = []; },
    'redis.volumes' => static function (array &$s): void { $s['redis']['volumes'][0]['volume']['nocopy'] = true; },
    'redis.command' => static function (array &$s): void { $s['redis']['command'][8] = 'allkeys-lru'; },
    'pgsql.tmpfs' => static function (array &$s): void { $s['pgsql']['tmpfs'] = ['/var/lib/postgresql']; },
];
foreach ($negative as $property => $mutate) {
    $realtimeFixture = str_starts_with($property, 'community-realtime.');
    $broken = $realtimeFixture ? $realtime : $config;
    $mutate($broken['services']);
    if (! in_array($property, violations($broken, $realtimeFixture ? $expected + $profiled : $expected), true)) {
        echo "checker.negative.$property\n";
        exit(1);
    }
}
echo "compose-prod-hardening: both secret modes, 14 HTTP budgets, CLI memory, trusted proxy policy, read-only OPcache, 14 nocopy volumes, 14 SIGQUIT and 24 SIGTERM default roles, scoped wire env, Community Reverb process, rollout settings and ".count($negative)." negative fixtures passed\n";
PHP
