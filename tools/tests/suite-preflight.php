<?php

declare(strict_types=1);

// Real preflight over disposable metadata; Docker image inspect is a PATH mock.
$root = dirname(__DIR__, 2);
$temporary = $root.'/storage/hybrid/preflight-'.bin2hex(random_bytes(6));
mkdir($temporary.'/tools/bin/lib', 0775, true);
mkdir($temporary.'/apps/school/vendor/composer', 0775, true);
mkdir($temporary.'/storage/hybrid', 0775, true);
mkdir($temporary.'/mock');
copy($root.'/tools/bin/lib/suite-preflight.php', $temporary.'/tools/bin/lib/suite-preflight.php');
copy($root.'/tools/bin/lib/timing.php', $temporary.'/tools/bin/lib/timing.php');
file_put_contents($temporary.'/mock/docker', "#!/bin/sh\nexit \"\${MOCK_IMAGE_EXIT:-0}\"\n");
chmod($temporary.'/mock/docker', 0755);
$vendor = $temporary.'/apps/school/vendor';
$package = ['name' => 'vendor/package', 'version' => '1.0.0', 'dist' => ['type' => 'zip', 'url' => 'https://example.invalid/package'], 'autoload' => []];
$lock = json_encode(['packages' => [$package], 'packages-dev' => []]);
file_put_contents($temporary.'/apps/school/composer.lock', $lock);
file_put_contents($vendor.'/.edufy-lock.sha256', hash('sha256', $lock));
file_put_contents($vendor.'/autoload.php', '<?php');
$metadata = json_encode(['packages' => [$package]]);
file_put_contents($vendor.'/composer/installed.json', $metadata);
$passed = 0;
function checkPreflight(int $expected, string $diagnostic, array $extra = []): void
{
    global $temporary, $passed;
    $process = proc_open([PHP_BINARY, $temporary.'/tools/bin/lib/suite-preflight.php', 'school', '1'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $temporary,
        array_replace(getenv(), ['PATH' => $temporary.'/mock:'.getenv('PATH'), 'EDUFY_TOOLS_UID' => '1000', 'EDUFY_TOOLS_GID' => '1000'], $extra));
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== $expected || ! str_contains($output, $diagnostic)) {
        throw new RuntimeException('FAIL '.$diagnostic.': '.$exit.' '.$output);
    }
    echo 'PASS '.$diagnostic."\n";
    $passed++;
}
try {
    checkPreflight(0, 'install=not-predicted');
    checkPreflight(2, 'missing/unavailable image', ['MOCK_IMAGE_EXIT' => '1']);
    $changed = $package;
    $changed['dist']['url'] = 'https://example.invalid/stale';
    file_put_contents($vendor.'/composer/installed.json', json_encode(['packages' => [$changed]]));
    checkPreflight(2, 'installed metadata differs from lock');
    file_put_contents($vendor.'/composer/installed.json', '{"packages":[]}');
    checkPreflight(2, 'partial vendor');
    file_put_contents($vendor.'/composer/installed.json', $metadata);
    unlink($vendor.'/.edufy-lock.sha256');
    checkPreflight(0, 'lock=drift/missing-marker install=needed');
    unlink($vendor.'/autoload.php');
    checkPreflight(0, 'vendor=missing');
    file_put_contents($vendor.'/autoload.php', '<?php');
    file_put_contents($vendor.'/.edufy-lock.sha256', hash('sha256', $lock));
    if (posix_geteuid() !== 0) {
        chmod($vendor, 0555);
        checkPreflight(2, 'host cannot write');
        chmod($vendor, 0755);
    }
    echo "suite preflight: {$passed} pass (no real Docker, install or database)\n";
} finally {
    chmod($vendor, 0755);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($temporary);
}
