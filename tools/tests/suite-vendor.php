<?php

declare(strict_types=1);

// Parent preparation regression: disposable vendors and the unchanged rsync comparator, no Docker/Composer installs.
use function EdufyTools\suiteVendorSync;

require __DIR__.'/../bin/lib/suite-vendor.php';

$root = dirname(__DIR__, 2);
$temporary = sys_get_temp_dir().'/edufy-suite-vendor-'.bin2hex(random_bytes(8));
mkdir($temporary);
$passed = 0;
$failed = 0;
$number = 0;
$put = static function (string $path, string $contents): void {
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0775, true);
    }
    file_put_contents($path, $contents);
};
$json = static fn (string $path, array $value) => $put($path, json_encode($value, JSON_THROW_ON_ERROR));
$expect = static function (bool $condition, string $name) use (&$passed, &$failed): void {
    if (! $condition) {
        $failed++;
        echo 'FAIL '.$name.PHP_EOL;

        return;
    }
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
};
$remove = static function (string $path) use (&$remove): void {
    if (is_link($path) || ! is_dir($path)) {
        unlink($path);

        return;
    }
    chmod($path, 0700);
    foreach (scandir($path) as $name) {
        if ($name !== '.' && $name !== '..') {
            $remove($path.'/'.$name);
        }
    }
    rmdir($path);
};
$snapshot = static function (string $path): array {
    $snapshot = [];
    $visit = static function (string $directory, string $relative = '') use (&$visit, &$snapshot): void {
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $file) {
            $key = $relative.$file->getFilename();
            if ($file->isLink()) {
                $snapshot[$key] = ['link' => readlink($file->getPathname())];
            } elseif ($file->isDir()) {
                $visit($file->getPathname(), $key.'/');
            } else {
                clearstatcache(true, $file->getPathname());
                $snapshot[$key] = [hash_file('sha256', $file->getPathname()), $file->getPerms() & 07777,
                    filemtime($file->getPathname()), filegroup($file->getPathname()), lstat($file->getPathname())['nlink']];
            }
        }
    };
    $visit($path);
    ksort($snapshot);

    return $snapshot;
};
$fixture = static function () use ($temporary, &$number, $put, $json): array {
    $path = $temporary.'/checkout with spaces '.++$number;
    $packages = [];
    foreach (['edufy/journal' => 'modules/school/Journal', 'edufy/kernel' => 'packages/kernel'] as $name => $directory) {
        $manifest = ['name' => $name, 'autoload' => ['psr-4' => ['Fixture\\' => 'src/']],
            'archive' => ['exclude' => ['/ignored/']]];
        $json($path.'/'.$directory.'/composer.json', $manifest);
        $json($path.'/apps/school/vendor/'.$name.'/composer.json', $manifest);
        $put($path.'/'.$directory.'/src/Value.php', "<?php return 'new';\n");
        $put($path.'/apps/school/vendor/'.$name.'/src/Value.php', "<?php return 'old';\n");
        touch($path.'/'.$directory.'/src/Value.php', 1700000000);
        touch($path.'/apps/school/vendor/'.$name.'/src/Value.php', 1700000000);
        $packages[] = $manifest + ['version' => 'dev-main',
            'dist' => ['type' => 'path', 'url' => '../../'.$directory, 'reference' => 'fixture']];
    }
    $packages[] = ['name' => 'third/party', 'version' => '1.0',
        'dist' => ['type' => 'zip', 'url' => 'https://invalid.example/never-fetch']];
    $json($path.'/apps/school/composer.json', ['name' => 'fixture/app']);
    $json($path.'/apps/school/composer.lock', ['packages' => $packages, 'packages-dev' => []]);
    $json($path.'/apps/school/vendor/composer/installed.json', ['packages' => $packages]);
    $put($path.'/apps/school/vendor/autoload.php', '<?php');
    $put($path.'/apps/school/vendor/third/party/Keep.php', 'third party unchanged');
    $put($path.'/apps/school/vendor/.edufy-lock.sha256', hash_file('sha256', $path.'/apps/school/composer.lock')."\n");

    return ['root' => $path, 'source' => $path.'/modules/school/Journal',
        'target' => $path.'/apps/school/vendor/edufy/journal', 'vendor' => $path.'/apps/school/vendor', 'packages' => $packages];
};
$case = static function (string $name, callable $test) use ($fixture, $expect): void {
    try {
        $test($fixture());
    } catch (Throwable $error) {
        $expect(false, $name.': '.$error->getMessage());
    }
};
$cli = static function (array $fixture, string $mode = 'sync', int $dumpExit = 0) use ($root, $put): array {
    foreach (['suite-vendor.php', 'test-vendor.php', 'vendor-sync.php', 'timing.php'] as $file) {
        $put($fixture['root'].'/tools/bin/lib/'.$file, file_get_contents($root.'/tools/bin/lib/'.$file));
    }
    $put($fixture['root'].'/dump.php', <<<'PHP'
<?php
file_put_contents(getenv('FIXTURE_DUMP_LOG'), json_encode(array_slice($argv, 1))."\n", FILE_APPEND);
exit((int) getenv('FIXTURE_DUMP_EXIT'));
PHP);
    $dump = escapeshellarg(PHP_BINARY).' '.escapeshellarg($fixture['root'].'/dump.php').' dump-autoload';
    $command = [PHP_BINARY, $fixture['root'].'/tools/bin/lib/vendor-sync.php', $mode, 'school'];
    if ($mode === 'sync') {
        $command = [...$command, $dump, '--strict'];
    }
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'],
        1 => ['file', $fixture['root'].'/cli.stdout', 'w'], 2 => ['file', $fixture['root'].'/cli.stderr', 'w']],
        $pipes, null, array_replace(getenv(), ['FIXTURE_DUMP_LOG' => $fixture['root'].'/dump.log',
            'FIXTURE_DUMP_EXIT' => (string) $dumpExit, 'EDUFY_TIMING_FILE' => '']));

    return [is_resource($process) ? proc_close($process) : 255,
        is_file($fixture['root'].'/dump.log') ? file($fixture['root'].'/dump.log', FILE_IGNORE_NEW_LINES) : []];
};

try {
    exec('command -v rsync', $rsync, $exit);
    if ($exit !== 0) {
        throw new RuntimeException('rsync required for the unchanged canonical vendorCheck comparator');
    }

    $case('fresh strict parity', static function (array $f) use ($expect, $put): void {
        $dumps = 0;
        $dump = static function () use (&$dumps): int {
            $dumps++;

            return 0;
        };
        $source = $f['source'].'/src/Value.php';
        $target = $f['target'].'/src/Value.php';
        $third = $f['vendor'].'/third/party/Keep.php';
        $thirdStat = stat($third);
        $expect(suiteVendorSync($f['root'], 'school', $dump) === 0, 'same-size/same-mtime source and vendor difference is repaired');
        $expect(hash_file('sha256', $source) === hash_file('sha256', $target)
            && file_get_contents($f['vendor'].'/edufy/kernel/src/Value.php') === "<?php return 'new';\n",
            'all path package bytes are current');
        $expect(vendorCheck($f['root'], 'school') === 0 && $dumps === 0, 'fresh strict sync matches old canonical checksum with no content-only autoload');
        $expect(stat($third) === $thirdStat, 'locked third-party tree is untouched');
        $put($source, "<?php return 'upd';\n");
        touch($source, 1700000000);
        $expect(suiteVendorSync($f['root'], 'school', $dump) === 0 && file_get_contents($target) === "<?php return 'upd';\n"
            && vendorCheck($f['root'], 'school') === 0, 'same-size/same-mtime source mutation invalidates fresh preparation');
        $put($target, "<?php return 'bad';\n");
        touch($target, 1700000000);
        $expect(suiteVendorSync($f['root'], 'school', $dump) === 0 && file_get_contents($target) === "<?php return 'upd';\n"
            && vendorCheck($f['root'], 'school') === 0, 'same-size/same-mtime vendor mutation invalidates fresh preparation');
        clearstatcache(true, $target);
        $before = stat($target);
        $expect(suiteVendorSync($f['root'], 'school', $dump) === 0 && stat($target) === $before && $dumps === 0,
            'unchanged repeat verifies without replacing files or rebuilding autoload');
    });

    $case('metadata parity', static function (array $f) use ($expect): void {
        $expect(suiteVendorSync($f['root'], 'school') === 0, 'metadata fixture initially prepares');
        $source = $f['source'].'/src/Value.php';
        $target = $f['target'].'/src/Value.php';
        chmod($source, 0750);
        touch($source, 1600000000);
        chmod($target, 0600);
        touch($target, 1700000000);
        $expect(vendorCheck($f['root'], 'school') === 1, 'unchanged canonical checksum catches file mode and timestamp drift');
        $expect(suiteVendorSync($f['root'], 'school') === 0 && vendorCheck($f['root'], 'school') === 0,
            'strict metadata normalization restores canonical mode/mtime parity');
        clearstatcache();
        $expect((fileperms($target) & 07777) === 0750 && filemtime($target) === 1600000000,
            'source permissions and mtime are preserved exactly');
        $groups = array_values(array_filter(posix_getgroups(), static fn (int $group): bool => $group !== filegroup($source)));
        if ($groups === [] && posix_geteuid() === 0) {
            $groups[] = 65534;
        }
        if ($groups !== []) {
            if (! chgrp($source, $groups[0])) {
                throw new RuntimeException('cannot establish group drift fixture');
            }
            $expect(vendorCheck($f['root'], 'school') === 1, 'unchanged canonical checksum catches file group drift');
            $expect(suiteVendorSync($f['root'], 'school') === 0 && vendorCheck($f['root'], 'school') === 0,
                'strict metadata normalization restores group parity');
            clearstatcache();
            $expect(filegroup($target) === filegroup($source), 'source group is preserved exactly');
        } else {
            echo "SKIP group drift: process has no alternative assignable group\n";
        }
    });

    $case('structural/autoload/excludes', static function (array $f) use ($expect, $put): void {
        suiteVendorSync($f['root'], 'school');
        $put($f['source'].'/src/Added.php', '<?php // new class');
        $put($f['root'].'/packages/kernel/src/Added.php', '<?php // another package class');
        $put($f['target'].'/src/Removed.php', '<?php // obsolete class');
        $dumps = 0;
        $dump = static function () use (&$dumps): int {
            $dumps++;

            return 0;
        };
        $expect(suiteVendorSync($f['root'], 'school', $dump) === 0 && $dumps === 1,
            'two structural package changes trigger one autoload callback');
        $expect(is_file($f['target'].'/src/Added.php') && ! file_exists($f['target'].'/src/Removed.php')
            && vendorCheck($f['root'], 'school') === 0, 'add/delete preparation matches old canonical checksum');
        $expect(suiteVendorSync($f['root'], 'school', $dump) === 0 && $dumps === 1, 'unchanged structure does not repeat autoload callback');
        $put($f['source'].'/ignored/Secret.php', 'archive excluded');
        $put($f['source'].'/.gitattributes', "/docs export-ignore\n");
        $put($f['source'].'/docs/Internal.md', 'export excluded');
        $put($f['source'].'/vendor/nested/Skip.php', 'nested dependency');
        $put($f['source'].'/node_modules/nested/Skip.js', 'nested dependency');
        $expect(suiteVendorSync($f['root'], 'school', $dump) === 0
            && ! file_exists($f['target'].'/ignored') && ! file_exists($f['target'].'/docs')
            && ! file_exists($f['target'].'/vendor') && ! file_exists($f['target'].'/node_modules')
            && vendorCheck($f['root'], 'school') === 0, 'archive/export/nested dependency exclusions retain canonical parity');
        $put($f['source'].'/src/Retry.php', '<?php // interrupted autoload');
        $expect(suiteVendorSync($f['root'], 'school', static fn (): int => 7) === 1,
            'unknown nonzero autoload error is error1, never install-needed2');
        $pending = $f['vendor'].'/.edufy-test-autoload-pending';
        $expect(is_file($pending), 'failed autoload retains pending marker');
        $before = $dumps;
        $expect(suiteVendorSync($f['root'], 'school', $dump) === 0 && $dumps === $before + 1
            && ! file_exists($pending) && vendorCheck($f['root'], 'school') === 0,
            'retry completes pending autoload once and restores canonical parity');
    });

    $case('all package metadata checked before writes', static function (array $f) use ($expect, $put, $snapshot): void {
        $before = $snapshot($f['vendor']);
        $put($f['root'].'/packages/kernel/composer.json', '{"name":"edufy/kernel","require":{"new/pkg":"*"}}');
        $calls = 0;
        $code = suiteVendorSync($f['root'], 'school', static function () use (&$calls): int {
            $calls++;

            return 0;
        });
        $expect($code === 2 && $snapshot($f['vendor']) === $before && $calls === 0,
            'package manifest drift returns install-needed2 before copying the earlier stale package');
    });
    foreach (['missing-vendor', 'missing-marker', 'marker-drift', 'missing-lock'] as $kind) {
        $case($kind, static function (array $f) use ($kind, $expect, $remove, $put): void {
            if ($kind === 'missing-vendor') {
                $remove($f['vendor']);
            } elseif ($kind === 'missing-marker') {
                unlink($f['vendor'].'/.edufy-lock.sha256');
            } elseif ($kind === 'marker-drift') {
                $put($f['vendor'].'/.edufy-lock.sha256', str_repeat('0', 64)."\n");
            } else {
                unlink($f['root'].'/apps/school/composer.lock');
            }
            $calls = 0;
            $code = suiteVendorSync($f['root'], 'school', static function () use (&$calls): int {
                $calls++;

                return 0;
            });
            $expected = $kind === 'missing-lock' ? 1 : 2;
            $reason = $kind === 'missing-lock'
                ? 'missing-lock is error1: install must not generate a new lock/dependency pins'
                : $kind.' is explicit install-needed2 without an attempted install/dump';
            $expect($code === $expected && $calls === 0, $reason);
        });
    }
    foreach (['stale-installed', 'partial-installed', 'malformed-installed'] as $kind) {
        $case($kind, static function (array $f) use ($kind, $expect, $put, $json, $snapshot): void {
            if ($kind === 'malformed-installed') {
                $put($f['vendor'].'/composer/installed.json', '{broken');
            } else {
                $packages = $f['packages'];
                if ($kind === 'partial-installed') {
                    array_pop($packages);
                } else {
                    $packages[0]['version'] = 'wrong';
                }
                $json($f['vendor'].'/composer/installed.json', ['packages' => $packages]);
            }
            $before = $snapshot($f['vendor']);
            $expect(suiteVendorSync($f['root'], 'school', static fn (): int => 0) === 1
                && $snapshot($f['vendor']) === $before, $kind.' is error1 and never partially repairs path packages');
        });
    }
    foreach (['source-symlink', 'target-symlink', 'target-hardlink', 'marker-symlink', 'marker-hardlink', 'whole-vendor-symlink'] as $kind) {
        $case($kind, static function (array $f) use ($kind, $expect, $put, $snapshot): void {
            $outside = $f['root'].'/unrelated.php';
            $put($outside, '<?php // unrelated inode');
            if ($kind === 'source-symlink') {
                symlink($outside, $f['source'].'/src/Outside.php');
            } elseif ($kind === 'target-symlink') {
                symlink($outside, $f['target'].'/src/Outside.php');
            } elseif ($kind === 'target-hardlink') {
                link($outside, $f['target'].'/src/Outside.php');
            } elseif ($kind === 'whole-vendor-symlink') {
                rename($f['vendor'], $f['vendor'].'-saved');
                symlink($f['vendor'].'-saved', $f['vendor']);
            } else {
                $marker = $f['vendor'].'/.edufy-lock.sha256';
                rename($marker, $f['root'].'/external-marker');
                if ($kind === 'marker-symlink') {
                    symlink($f['root'].'/external-marker', $marker);
                } else {
                    link($f['root'].'/external-marker', $marker);
                }
            }
            $before = $snapshot($f['vendor']);
            $outsideHash = hash_file('sha256', $outside);
            $expect(suiteVendorSync($f['root'], 'school', static fn (): int => 0) === 1,
                $kind.' returns error1, never install-needed2');
            $expect($snapshot($f['vendor']) === $before && hash_file('sha256', $outside) === $outsideHash,
                $kind.' refuses before writes to vendor or unrelated inode');
        });
    }

    // Installation authorization must never bypass metadata indirection checks, even without a lock marker.
    foreach (['dangling-installed', 'dangling-installed-no-marker', 'composer-link',
        'composer-link-no-marker', 'autoload-link-no-marker'] as $kind) {
        $case($kind, static function (array $f) use ($kind, $expect, $put, $snapshot): void {
            $external = $f['root'].'/external-metadata';
            $sentinel = $external.'/sentinel.php';
            $put($sentinel, '<?php // preserve external metadata inode');
            if (str_starts_with($kind, 'dangling-installed')) {
                unlink($f['vendor'].'/composer/installed.json');
                symlink($external.'/absent-installed.json', $f['vendor'].'/composer/installed.json');
            } elseif (str_starts_with($kind, 'composer-link')) {
                rename($f['vendor'].'/composer', $f['root'].'/composer-saved');
                symlink($external, $f['vendor'].'/composer');
            } else {
                unlink($f['vendor'].'/autoload.php');
                symlink($sentinel, $f['vendor'].'/autoload.php');
            }
            if (str_ends_with($kind, '-no-marker')) {
                unlink($f['vendor'].'/.edufy-lock.sha256');
            }
            $before = $snapshot($f['vendor']);
            $externalBefore = $snapshot($external);
            $sentinelInode = fileinode($sentinel);
            $dumps = 0;
            $code = suiteVendorSync($f['root'], 'school', static function () use (&$dumps): int {
                $dumps++;

                return 0;
            });
            $expect($code === 1 && $dumps === 0, $kind.' refuses as error1 before any dump/install authorization');
            $expect($snapshot($f['vendor']) === $before && $snapshot($external) === $externalBefore
                && fileinode($sentinel) === $sentinelInode && ! file_exists($external.'/absent-installed.json'),
                $kind.' leaves vendor metadata and the external sentinel inode unchanged');
        });
    }

    $case('permission failure', static function (array $f) use ($expect): void {
        chmod($f['target'].'/src', 0555);
        if (is_writable($f['target'].'/src')) {
            echo "SKIP permission denial: process bypasses directory mode bits\n";

            return;
        }
        $expect(suiteVendorSync($f['root'], 'school', static fn (): int => 0) === 1,
            'unwritable target returns error1 without permission escalation/install');
    });
    $case('structural callback metadata race', static function (array $f) use ($expect, $put): void {
        suiteVendorSync($f['root'], 'school');
        $put($f['source'].'/src/New.php', '<?php // autoload changes');
        $put($f['root'].'/foreign.php', '<?php // protect inode');
        $code = suiteVendorSync($f['root'], 'school', static function () use ($f): int {
            unlink($f['target'].'/src/Value.php');
            link($f['root'].'/foreign.php', $f['target'].'/src/Value.php');

            return 0;
        });
        $expect($code === 1 && file_get_contents($f['root'].'/foreign.php') === '<?php // protect inode',
            'hardlink introduced by autoload callback is refused before metadata normalization');
    });

    $case('strict CLI dispatch', static function (array $f) use ($expect, $put, $cli): void {
        $put($f['source'].'/src/Cli.php', '<?php // structural CLI repair');
        [$code, $calls] = $cli($f);
        $expect($code === 0 && $calls === ['["dump-autoload"]'], 'real --strict CLI dispatch repairs and calls only supplied dump-autoload once');
        [$code] = $cli($f, 'check');
        $expect($code === 0, 'unchanged legacy check CLI accepts strict prepared fixture');
        $put($f['source'].'/src/CliRetry.php', '<?php // failed CLI dump');
        [$code, $calls] = $cli($f, 'sync', 19);
        $expect($code === 1 && count($calls) === 2 && is_file($f['vendor'].'/.edufy-test-autoload-pending'),
            'strict CLI unexpected callback exit19 refuses as error1 with pending state');
        [$code, $calls] = $cli($f);
        $expect($code === 0 && count($calls) === 3 && vendorCheck($f['root'], 'school') === 0,
            'real strict CLI retries pending dump without installing or skipping canonical comparison');
    });
    echo "suite-vendor: {$passed} passed, {$failed} failed (disposable fixtures, canonical rsync checksum)\n";
} finally {
    $remove($temporary);
}
exit($failed === 0 ? 0 : 1);
