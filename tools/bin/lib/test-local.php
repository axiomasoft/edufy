<?php

declare(strict_types=1);

/*
 * tools/bin/test <service> [filter] — the only local way to run a service's module tests (guarded isolation, stale vendor
 * copies). Host side: (1) sync every path package of apps/<service> (vendor/composer/installed.json, dist type path)
 * into its vendor copy offline (only changed files move; dependency metadata changes require explicit setup),
 * (2) run `tools/bin/test module <Module> --suite integration [--filter]` for
 * every module of modules/<service>/ in the test container on a disposable PostgreSQL (one compose project per run).
 * Step 0 (fail fast, same check as gate step 7): pint --test on PHP files changed vs @{push} (committed + working tree).
 */
function localServiceTests(string $root, string $service, ?string $filter): int
{
    $compose = localToolsCompose($root);

    if (localPint($root, $compose) !== 0) {
        fwrite(STDERR, "test: pint --test failed on changed files (fix: tools/vendor/bin/pint <files> in the tools container)\n");

        return 1;
    }

    $fixtureOwners = [];
    exec('php '.escapeshellarg($root.'/tools/tests/owner-fixture-apps.php').' '.escapeshellarg($service), $fixtureOwners, $fixtureExit);
    if ($fixtureExit !== 0) {
        return 1;
    }
    $selected = array_values(array_unique([$service, ...preg_split('/\s+/', trim(implode(' ', $fixtureOwners)), flags: PREG_SPLIT_NO_EMPTY)]));
    foreach ($selected as $selectedService) {
        if (localSyncService($root, $selectedService, $compose) !== 0) {
            return 1;
        }
    }

    $modules = array_map('basename', glob("{$root}/modules/{$service}/*", GLOB_ONLYDIR) ?: []);
    $run = 'l'.substr(md5($service.microtime()), 0, 10);
    $results = 'storage/hybrid/local/'.$run;
    if (! mkdir($root.'/'.$results, 0775, true)) {
        throw new RuntimeException('Cannot create local test results directory.');
    }
    $project = "edufy-local-{$run}";
    if (localRun("{$compose} -p {$project} --profile db up -d --wait pgsql >/dev/null 2>&1") !== 0) {
        fwrite(STDERR, "test: pgsql did not start\n");

        return 1;
    }
    $rc = 0;
    try {
        foreach ($modules as $module) {
            $manifestPath = $root.'/modules/'.$service.'/'.$module.'/tests/owner-boundaries.json';
            $manifest = is_file($manifestPath) ? json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR) : [];
            $isolated = implode('|', array_map(static fn (string $name): string => preg_quote($name, '~'), $manifest['isolated_tests'] ?? []));
            // Keep strict schema isolation separate from companion-owner fixtures, as service-suites.sh does.
            $runs = $filter === null && $isolated !== ''
                ? [$module.'-isolated' => $isolated, $module => '^(?!.*('.$isolated.'))']
                : [$module => $filter];
            foreach ($runs as $resultName => $runFilter) {
                $cmd = "{$compose} -p {$project} --profile db run --rm --no-deps -T -e TEST_RUN_ID={$run} test module {$module} --suite integration"
                    .' '.escapeshellarg('--out='.$results.'/'.$resultName.'.json')
                    .($runFilter !== null ? ' '.escapeshellarg("--filter={$runFilter}") : '');
                $code = localRun($cmd);
                if (is_file($root.'/'.$results.'/'.$resultName.'.json')) {
                    echo 'test: result '.$results.'/'.$resultName.'.json'.PHP_EOL;
                }
                // 3 = no tests discovered/all deferred: not a failure for a local run.
                $rc = ($code === 0 || $code === 3) ? $rc : 1;
            }
        }
    } finally {
        localRun("{$compose} -p {$project} --profile db down -v >/dev/null 2>&1");
    }

    return $rc;
}

function localToolsCompose(string $root): string
{
    $uid = getenv('EDUFY_TOOLS_UID') !== false ? getenv('EDUFY_TOOLS_UID') : (string) posix_geteuid();
    $gid = getenv('EDUFY_TOOLS_GID') !== false ? getenv('EDUFY_TOOLS_GID') : (string) posix_getegid();
    $env = 'COMPOSE_DISABLE_ENV_FILE=1 EDUFY_TOOLS_UID='.escapeshellarg($uid).' EDUFY_TOOLS_GID='.escapeshellarg($gid);

    return "{$env} docker compose -f ".escapeshellarg($root.'/docker/compose.tools.yaml');
}

function localSyncService(string $root, string $service, string $compose): int
{
    require_once __DIR__.'/test-vendor.php';
    try {
        \EdufyTools\testVendorSync($root, $service, static fn (): int => localRun("{$compose} -p edufy-sync-{$service} run --rm --no-deps -T -e COMPOSER_DISABLE_NETWORK=1 --entrypoint composer tools --no-plugins --no-scripts --no-interaction -d ".escapeshellarg('apps/'.$service).' dump-autoload -o -q'));
    } catch (RuntimeException $error) {
        fwrite(STDERR, 'test: '.$error->getMessage().PHP_EOL);

        return 1;
    }

    return 0;
}

function localPint(string $root, string $compose): int
{
    $base = trim((string) shell_exec('git -C '.escapeshellarg($root).' rev-parse -q --verify @{push} 2>/dev/null'));
    $list = (string) shell_exec('git -C '.escapeshellarg($root).' diff --name-only --diff-filter=ACMR '.($base !== '' ? escapeshellarg($base) : 'HEAD').' 2>/dev/null')
        .(string) shell_exec('git -C '.escapeshellarg($root).' ls-files --others --exclude-standard 2>/dev/null');
    $files = array_values(array_unique(array_filter(explode("\n", $list), static fn (string $f): bool => $f !== ''
        && is_file("{$root}/{$f}") && (str_ends_with($f, '.php') || (str_starts_with($f, 'tools/bin/') && ! str_contains($f, '.'))))));
    if ($files === []) {
        echo "test: pint: no changed PHP files\n";

        return 0;
    }
    if (! is_executable("{$root}/tools/vendor/bin/pint")) {
        fwrite(STDERR, "test: tools/vendor/bin/pint missing; set up tools dependencies explicitly\n");

        return 1;
    }
    echo 'test: pint --test on '.count($files)." changed file(s)\n";

    return localRun("{$compose} -p edufy-pint run --rm --no-deps -T --entrypoint tools/vendor/bin/pint tools --test "
        .implode(' ', array_map('escapeshellarg', $files)));
}

function localRun(string $command): int
{
    passthru($command, $rc);

    return $rc;
}
