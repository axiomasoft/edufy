<?php

declare(strict_types=1);

// Focused offline startup regression: disposable app mirrors, no app dependencies, database or Docker.
require __DIR__.'/../bin/test';
require __DIR__.'/../bin/lib/test-vendor.php';
require __DIR__.'/../bin/lib/test-local.php';

use function EdufyTools\removeTree;
use function EdufyTools\root;
use function EdufyTools\testVendorSync;

$temporary = root().'/storage/hybrid/test-vendor-'.bin2hex(random_bytes(6));
$fixture = $temporary.'/checkout with spaces';
$passed = 0;
$put = static function (string $path, string $contents) use ($fixture): void {
    if (! is_dir(dirname($fixture.'/'.$path))) {
        mkdir(dirname($fixture.'/'.$path), 0775, true);
    }
    file_put_contents($fixture.'/'.$path, $contents);
};
$json = static fn (string $path, array $data) => $put($path, json_encode($data, JSON_THROW_ON_ERROR));
$expect = static function (bool $condition, string $name) use (&$passed): void {
    if (! $condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
};
$refuses = static function (callable $action, string $diagnostic, string $name) use ($expect): void {
    try {
        $action();
    } catch (RuntimeException $error) {
        $expect(str_contains($error->getMessage(), $diagnostic), $name.': '.$error->getMessage());

        return;
    }
    throw new RuntimeException('FAIL '.$name.': unsafe preflight accepted');
};
$dumps = 0;
$dump = static function () use (&$dumps): int {
    $dumps++;

    return 0;
};
$sync = static fn () => testVendorSync($fixture, 'school', $dump);

try {
    $packages = [];
    foreach (['edufy/journal' => 'modules/school/Journal', 'edufy/kernel' => 'packages/kernel'] as $name => $source) {
        $manifest = ['name' => $name, 'autoload' => ['psr-4' => ['Fixture\\' => 'src/']], 'archive' => ['exclude' => ['/ignored/']]];
        $json($source.'/composer.json', $manifest);
        $json('apps/school/vendor/'.$name.'/composer.json', $manifest);
        $put($source.'/src/Value.php', "<?php return 'new';\n");
        $put('apps/school/vendor/'.$name.'/src/Value.php', "<?php return 'old';\n");
        $packages[] = $manifest + ['version' => 'dev-main', 'dist' => ['type' => 'path', 'url' => '../../'.$source, 'reference' => 'fixture']];
    }
    $packages[] = ['name' => 'third/party', 'version' => '1.0', 'dist' => ['type' => 'zip', 'url' => 'https://invalid.example/never-fetch']];
    $json('apps/school/composer.lock', ['packages' => $packages]);
    $json('apps/school/vendor/composer/installed.json', ['packages' => $packages]);
    $put('apps/school/vendor/autoload.php', '<?php');
    $put('apps/school/vendor/third/party/Keep.php', 'third party unchanged');
    $put('apps/identity/vendor/edufy/identity/Stale.php', 'unrelated stale copy');
    $source = $fixture.'/modules/school/Journal';
    $target = $fixture.'/apps/school/vendor/edufy/journal';
    $vendor = $fixture.'/apps/school/vendor';
    $pending = $vendor.'/.edufy-test-autoload-pending';
    $original = hash_file('sha256', $source.'/src/Value.php');
    $otherInode = fileinode($fixture.'/apps/identity/vendor/edufy/identity/Stale.php');
    touch($source.'/src/Value.php', 1700000000);
    touch($target.'/src/Value.php', 1700000000);
    $sync();
    $expect(hash_file('sha256', $target.'/src/Value.php') === $original, 'same size and timestamp still repairs stale module bytes');
    $expect(file_get_contents($vendor.'/edufy/kernel/src/Value.php') === "<?php return 'new';\n", 'selected app shared path packages are repaired');
    $expect($dumps === 0, 'content-only repair requires no Composer or lock stamp');
    $expect(file_get_contents($vendor.'/third/party/Keep.php') === 'third party unchanged', 'third party tree stays untouched');
    $expect(fileinode($fixture.'/apps/identity/vendor/edufy/identity/Stale.php') === $otherInode, 'other app vendor stays untouched');
    $before = stat($target.'/src/Value.php');
    $sync();
    clearstatcache();
    $expect(stat($target.'/src/Value.php') === $before && $dumps === 0, 'unchanged repeat neither copies files nor rebuilds autoload');

    $put('modules/school/Journal/src/Added.php', '<?php // new class');
    $put('apps/school/vendor/edufy/journal/src/Removed.php', '<?php // obsolete class');
    $sync();
    $expect(is_file($target.'/src/Added.php') && ! file_exists($target.'/src/Removed.php') && $dumps === 1,
        'added and deleted files repair the mirror and rebuild autoload once');
    $sync();
    $expect($dumps === 1 && ! file_exists($pending), 'structural repair has no repeated dump on the current tree');

    $put('modules/school/Journal/ignored/Secret.php', 'not exported');
    $put('modules/school/Journal/.gitattributes', "/docs export-ignore\n");
    $put('modules/school/Journal/docs/internal.md', 'not exported either');
    $put('modules/school/Journal/vendor/nested/Skip.php', 'nested vendor');
    $sync();
    $expect(! file_exists($target.'/ignored') && ! file_exists($target.'/docs') && ! file_exists($target.'/vendor'),
        'Composer archive/export exclusions and nested vendors stay excluded');

    $put('modules/school/Journal/src/Retry.php', '<?php // added before failed dump');
    $refuses(static fn () => testVendorSync($fixture, 'school', static fn (): int => 7), 'offline composer dump-autoload failed', 'failed autoload generation refuses startup');
    $expect(is_file($pending), 'failed generation retains a retry marker');
    $dumpBefore = $dumps;
    $sync();
    $expect($dumps === $dumpBefore + 1 && ! file_exists($pending), 'next current-tree preflight retries unfinished autoload generation');

    // Validate every package before mutating any of them.
    $put('modules/school/Journal/src/Value.php', "<?php return 'bad';\n");
    $put('packages/kernel/composer.json', '{"name":"edufy/kernel","require":{"other/pkg":"*"}}');
    $refuses($sync, 'package composer.json changed', 'dependency manifest drift requires explicit setup');
    $expect(file_get_contents($target.'/src/Value.php') === "<?php return 'new';\n", 'metadata refusal precedes all package writes');
    $put('modules/school/Journal/src/Value.php', "<?php return 'new';\n");
    $put('packages/kernel/composer.json', file_get_contents($vendor.'/edufy/kernel/composer.json'));
    $changed = $packages;
    $changed[0]['version'] = 'different';
    $json('apps/school/composer.lock', ['packages' => $changed]);
    $refuses($sync, 'installed metadata differs', 'lock drift never installs or silently mirrors');
    $json('apps/school/composer.lock', ['packages' => 'invalid']);
    $refuses($sync, 'invalid composer.lock packages', 'malformed lock shape refuses without an uncaught type error');
    $json('apps/school/composer.lock', ['packages' => $packages]);
    $put('apps/school/vendor/composer/installed.json', '{broken');
    $refuses($sync, 'invalid JSON', 'malformed Composer metadata has an actionable refusal');
    $json('apps/school/vendor/composer/installed.json', ['packages' => $packages]);

    foreach (['source' => $source.'/src/Outside.php', 'target' => $target.'/src/Outside.php'] as $kind => $link) {
        symlink($fixture.'/apps/identity/vendor/edufy/identity/Stale.php', $link);
        $refuses($sync, 'linked package entry', $kind.' file symlink cannot cross the mutation boundary');
        unlink($link);
    }
    link($fixture.'/apps/identity/vendor/edufy/identity/Stale.php', $target.'/src/Hardlink.php');
    $refuses($sync, 'linked or non-regular file', 'hardlinked vendor entries are refused');
    unlink($target.'/src/Hardlink.php');
    rename($target, $target.'-saved');
    symlink($source, $target);
    $sync();
    $expect(is_link($target) && hash_file('sha256', $source.'/src/Value.php') === $original, 'correct source symlinks are already current and never copied into');
    unlink($target);
    symlink($fixture.'/apps/identity/vendor/edufy/identity', $target);
    $refuses($sync, 'vendor link does not point', 'foreign package symlink is refused');
    unlink($target);
    rename($target.'-saved', $target);
    rename($vendor, $vendor.'-saved');
    symlink($vendor.'-saved', $vendor);
    $refuses($sync, 'missing or linked directory', 'linked whole vendor tree is refused');
    unlink($vendor);
    rename($vendor.'-saved', $vendor);
    $changed = $packages;
    $changed[0]['dist']['url'] = '../../apps/identity/vendor/edufy/identity';
    $json('apps/school/composer.lock', ['packages' => $changed]);
    $json('apps/school/vendor/composer/installed.json', ['packages' => $changed]);
    $refuses($sync, 'outside this checkout/service', 'path source outside package roots is refused');
    $json('apps/school/composer.lock', ['packages' => $packages]);
    $json('apps/school/vendor/composer/installed.json', ['packages' => $packages]);
    $expect(hash_file('sha256', $source.'/src/Value.php') === $original, 'preflight never modifies current module source');

    $put('modules/school/Journal/src/Value.php', "<?php return 'upd';\n");
    chmod($target.'/src', 0555);
    try {
        if (! is_writable($target.'/src')) {
            $refuses($sync, 'cannot write directory', 'unwritable mirror fails clearly without chmod/chown escalation');
        } else {
            echo "SKIP permission denial fixture: current user bypasses directory write permissions\n";
        }
    } finally {
        chmod($target.'/src', 0775);
    }
    $put('modules/school/Journal/src/Value.php', "<?php return 'new';\n");

    // Default rebuild must use only offline dump-autoload, with plugins and scripts disabled.
    $put('fake-bin/composer', <<<'PHP'
#!/usr/bin/env php
<?php
file_put_contents(getenv('TEST_VENDOR_LOG'), json_encode(['args' => $argv, 'network' => getenv('COMPOSER_DISABLE_NETWORK')]));
exit(in_array('dump-autoload', $argv, true) && ! in_array('install', $argv, true) ? 0 : 77);
PHP);
    chmod($fixture.'/fake-bin/composer', 0755);
    $previousPath = getenv('PATH');
    putenv('PATH='.$fixture.'/fake-bin:'.$previousPath);
    putenv('TEST_VENDOR_LOG='.$temporary.'/composer.json');
    $put('modules/school/Journal/src/Offline.php', '<?php');
    testVendorSync($fixture, 'school');
    $receipt = json_decode(file_get_contents($temporary.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $expect($receipt['network'] === '1' && array_diff(['--no-plugins', '--no-scripts', '--no-interaction', 'dump-autoload'], $receipt['args']) === [],
        'default Composer invocation disables network, plugins and scripts');
    putenv('PATH='.$previousPath);

    // The host helper uses the same preflight, without the former install fallback.
    $put('fake-compose.php', '<?php file_put_contents(getenv("TEST_VENDOR_LOG"), json_encode($argv));');
    $put('modules/school/Journal/src/Host.php', '<?php');
    $expect(localSyncService($fixture, 'school', escapeshellarg(PHP_BINARY).' '.escapeshellarg($fixture.'/fake-compose.php')) === 0,
        'host helper syncs a structural change through its Compose callback');
    $arguments = json_decode(file_get_contents($temporary.'/composer.json'), true);
    $expect(in_array('COMPOSER_DISABLE_NETWORK=1', $arguments, true) && in_array('--no-scripts', $arguments, true)
        && ! in_array('install', $arguments, true), 'host callback is offline and never requests install');
    $refuses(static fn () => testVendorSync($fixture, 'missing'), 'missing or linked directory', 'missing vendor refuses explicit setup rather than install');
    $previousUid = getenv('EDUFY_TOOLS_UID');
    $previousGid = getenv('EDUFY_TOOLS_GID');
    putenv('EDUFY_TOOLS_UID=0');
    putenv('EDUFY_TOOLS_GID=0');
    $compose = localToolsCompose($fixture);
    $expect(str_contains($compose, "EDUFY_TOOLS_UID='0' EDUFY_TOOLS_GID='0'")
        && str_contains($compose, escapeshellarg($fixture.'/docker/compose.tools.yaml')),
        'rootless 0:0 overrides survive host orchestration and checkout paths are quoted');
    putenv($previousUid === false ? 'EDUFY_TOOLS_UID' : 'EDUFY_TOOLS_UID='.$previousUid);
    putenv($previousGid === false ? 'EDUFY_TOOLS_GID' : 'EDUFY_TOOLS_GID='.$previousGid);

    // Exercise both actual scoped CLI dispatch paths with a tiny test child that reads the vendor copy.
    foreach (['tools/bin/test', 'tools/bin/lib/workspace.php', 'tools/bin/lib/test-ledger.php',
        'tools/bin/lib/vendor-sync.php', 'tools/bin/lib/test-vendor.php', 'tools/bin/lib/timing.php'] as $file) {
        $put($file, file_get_contents(root().'/'.$file));
    }
    $json('apps/school/service.json', ['id' => 'school', 'modules' => ['Journal']]);
    $json('apps/school/composer.json', ['name' => 'fixture/app']);
    $put('apps/school/bootstrap/providers.php', '<?php return [];');
    $testFile = 'modules/school/Journal/tests/Unit/ProbeTest.php';
    $put($testFile, '<?php // child probe');
    $put('apps/school/tests/Boot/ProbeTest.php', '<?php // child probe');
    $json('architecture/ledger/test-migration.json', ['schema_version' => 2, 'active' => ['schema_version' => 1,
        'obligations' => [], 'dependency_scan_exempt_files' => [], 'files' => [['file' => $testFile, 'status' => 'moved',
            'runner_results' => [], 'dependency_scan_exempt' => false, 'original_sha256' => null]]]]);
    $child = <<<'PHP'
<?php
if ((require dirname(__DIR__).'/edufy/journal/src/Value.php') !== 'new') exit(71);
$junit = $argv[array_search('--log-junit', $argv, true) + 1];
file_put_contents($junit, '<testsuites><testsuite><testcase name="current_vendor" assertions="1"/></testsuite></testsuites>');
PHP;
    $put('apps/school/vendor/bin/pest', $child);
    $put('apps/school/vendor/bin/phpunit', $child);
    $sync(); // Scaffolding adds a module test; keep the CLI probes focused on stale existing source.
    foreach (['module Journal --suite unit', 'service school --suite boot'] as $arguments) {
        $put('apps/school/vendor/edufy/journal/src/Value.php', "<?php return 'old';\n");
        $command = 'TEST_RUN_ID=vendor_probe '.escapeshellarg(PHP_BINARY).' '.escapeshellarg($fixture.'/tools/bin/test').' '.$arguments;
        exec($command.' 2>&1', $output, $exit);
        $expect($exit === 0, 'real '.$arguments.' repairs before invoking child: '.implode('; ', $output));
        unset($output);
    }
    echo "test-vendor: {$passed} checks passed (offline, no database)\n";
} finally {
    if (isset($previousPath)) {
        putenv('PATH='.$previousPath);
    }
    putenv('TEST_VENDOR_LOG');
    removeTree($temporary);
}
