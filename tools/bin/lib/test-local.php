<?php

declare(strict_types=1);

/*
 * tools/bin/test <service> [filter] — the only local way to run a service's module tests (C4.1 stability, stale vendor
 * copies). Host side: (1) sync every path package of apps/<service> (vendor/composer/installed.json, dist type path)
 * into its vendor copy with rsync (only changed files move; a changed package composer.json re-runs composer install
 * in the tools container, like the gate), (2) run `tools/bin/test module <Module> --suite integration [--filter]` for
 * every module of modules/<service>/ in the test container on a disposable PostgreSQL (one compose project per run).
 */
function localServiceTests(string $root, string $service, ?string $filter): int
{
    $app = "{$root}/apps/{$service}";
    $installed = "{$app}/vendor/composer/installed.json";
    $env = 'EDUFY_TOOLS_UID='.getmyuid().' EDUFY_TOOLS_GID='.getmygid();
    $compose = "{$env} docker compose -f {$root}/docker/compose.tools.yaml";
    $composerInstall = static fn (): int => localRun("{$compose} -p edufy-sync-{$service} run --rm --no-deps -T --entrypoint composer tools -d apps/{$service} install --prefer-dist --no-interaction --no-progress -q");

    if (! is_file($installed)) {
        echo "test: {$service}: no vendor — composer install\n";
        if ($composerInstall() !== 0) {
            return 1;
        }
    }
    $packages = json_decode((string) file_get_contents($installed), true, flags: JSON_THROW_ON_ERROR)['packages'] ?? [];
    $synced = 0;
    $reinstall = false;
    foreach ($packages as $package) {
        if (($package['dist']['type'] ?? null) !== 'path') {
            continue;
        }
        $source = realpath("{$app}/".$package['dist']['url']);
        $target = "{$app}/vendor/".$package['name'];
        if ($source === false || ! is_dir($target)) {
            $reinstall = true;

            continue;
        }
        $out = [];
        exec('rsync -a --delete -i --exclude=/vendor/ --exclude=/node_modules/ '.escapeshellarg($source.'/').' '.escapeshellarg($target.'/'), $out, $rc);
        if ($rc !== 0) {
            fwrite(STDERR, "test: rsync failed for {$package['name']}\n");

            return 1;
        }
        $changed = array_values(array_filter($out, static fn (string $l): bool => preg_match('/^[<>ch*]/', $l) === 1));
        $synced += count($changed);
        foreach ($changed as $line) {
            if (str_ends_with($line, ' composer.json')) {
                $reinstall = true;
            }
        }
    }
    echo "test: {$service}: synced {$synced} changed path-package file(s)".($reinstall ? '; composer.json changed — composer install' : '')."\n";
    if ($reinstall && $composerInstall() !== 0) {
        return 1;
    }

    $modules = array_map('basename', glob("{$root}/modules/{$service}/*", GLOB_ONLYDIR) ?: []);
    $run = 'l'.substr(md5($service.microtime()), 0, 10);
    $project = "edufy-local-{$run}";
    if (localRun("{$compose} -p {$project} --profile db up -d --wait pgsql >/dev/null 2>&1") !== 0) {
        fwrite(STDERR, "test: pgsql did not start\n");

        return 1;
    }
    $rc = 0;
    try {
        foreach ($modules as $module) {
            $cmd = "{$compose} -p {$project} --profile db run --rm --no-deps -T -e TEST_RUN_ID={$run} test module {$module} --suite integration"
                .($filter !== null ? ' '.escapeshellarg("--filter={$filter}") : '');
            $code = localRun($cmd);
            // 3 = no tests discovered/all deferred: not a failure for a local run.
            $rc = ($code === 0 || $code === 3) ? $rc : 1;
        }
    } finally {
        localRun("{$compose} -p {$project} --profile db down -v >/dev/null 2>&1");
    }

    return $rc;
}

function localRun(string $command): int
{
    passthru($command, $rc);

    return $rc;
}
