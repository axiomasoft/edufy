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
    $env = 'EDUFY_TOOLS_UID='.getmyuid().' EDUFY_TOOLS_GID='.getmygid();
    $compose = "{$env} docker compose -f {$root}/docker/compose.tools.yaml";
    $composerInstall = static fn (): int => localRun("{$compose} -p edufy-sync-{$service} run --rm --no-deps -T --entrypoint composer tools -d apps/{$service} install --prefer-dist --no-interaction --no-progress -q");

    require_once __DIR__.'/vendor-sync.php';
    $rc = vendorSync($root, $service, static fn (): int => localRun("{$compose} -p edufy-sync-{$service} run --rm --no-deps -T --entrypoint composer tools -d apps/{$service} dump-autoload -o -q"));
    if ($rc === 2) {
        echo "test: {$service}: composer install (no vendor, lock or package composer.json changed)\n";
        localRun("rm -rf {$app}/vendor/edufy {$app}/vendor/axiomasoft");
        if ($composerInstall() !== 0) {
            return 1;
        }
        vendorMarkInstalled($root, $service);
    } elseif ($rc !== 0) {
        return 1;
    } else {
        echo "test: {$service}: vendor synced\n";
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
