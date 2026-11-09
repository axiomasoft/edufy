<?php

declare(strict_types=1);
use App\Runtime\CacheIdentity;

// Standalone, no Laravel/Pest bootstrap, no DB or external I/O.
define('EDUFY_RUNTIME_CONTEXT', 'test');
require_once dirname(__DIR__, 4).'/bootstrap/runtime.php';
require_once dirname(__DIR__, 4).'/app/Runtime/CacheIdentity.php';

$root = dirname(__DIR__, 4);
$outputRoot = is_dir($root.'/storage/hybrid/a2-tooling') ? $root.'/storage/hybrid/a2-tooling' : $root.'/.artifacts/hybrid';
$directory = $outputRoot.'/bootstrap-tests-'.bin2hex(random_bytes(6));
mkdir($directory, 0700, recursive: true);
$count = 0;
$assert = static function (bool $condition, string $message) use (&$count): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $count++;
};
$reject = static function (callable $operation, string $message) use ($assert): void {
    try {
        $operation();
    } catch (RuntimeException $exception) {
        $assert(true, $message);

        return;
    }
    $assert(false, $message);
};
$environment = static function (?string $runtime, ?string $process): void {
    foreach (['APP_RUNTIME' => $runtime, 'APP_PROCESS' => $process] as $name => $value) {
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($value === null ? $name : $name.'='.$value);
    }
};
$fixture = static function (string $runtime, array $roles) use ($root, $directory): string {
    $base = $directory.'/'.$runtime;
    foreach (['bootstrap', 'runtime', 'vendor', 'app/Runtime'] as $path) {
        mkdir($base.'/'.$path, 0700, recursive: true);
    }
    copy($root.'/bootstrap/runtime.php', $base.'/bootstrap/runtime.php');
    copy($root.'/app/Runtime/CacheIdentity.php', $base.'/app/Runtime/CacheIdentity.php');
    file_put_contents($base.'/bootstrap/app.php', '<?php throw new RuntimeException("Application bootstrap sentinel");');
    file_put_contents($base.'/vendor/autoload.php', '<?php file_put_contents(__DIR__."/autoload-ran", "yes");');
    $processes = [];
    $digests = [];
    foreach ($roles as $role) {
        $process = (object) ['providers' => [], 'packages' => [], 'aliases' => (object) [], 'config' => [], 'records' => [], 'migration_paths' => []];
        $processes[$role] = $process;
        $digests[$role] = hash('sha256', edufy_runtime_canonical((object) ['process' => $process, 'records' => (object) []]));
    }
    $composition = ['schema_version' => 1, 'profiles' => [$runtime => ['modules' => [], 'processes' => $processes]], 'records' => (object) []];
    file_put_contents($base.'/runtime/composition.json', json_encode($composition, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    $files = [];
    foreach (['bootstrap/runtime.php', 'app/Runtime/CacheIdentity.php', 'bootstrap/app.php', 'vendor/autoload.php', 'runtime/composition.json'] as $path) {
        $files[$path] = hash_file('sha256', $base.'/'.$path);
    }
    $artifact = ['schema_version' => 1, 'runtime' => $runtime, 'allowed_processes' => $roles, 'revision' => str_repeat('a', 40),
        'composition_path' => 'runtime/composition.json', 'composition_sha256' => $files['runtime/composition.json'],
        'process_composition_sha256' => $digests, 'files' => $files];
    file_put_contents($base.'/artifact.json', json_encode($artifact, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

    return $base;
};
try {
    $profiles = edufy_runtime_json($root.'/architecture/manifests/profiles.json')['profiles'];
    $pairs = 0;
    foreach ($profiles as $profile) {
        $base = $fixture($profile['id'], $profile['process_roles']);
        foreach ($profile['process_roles'] as $role) {
            $environment($profile['id'], $role);
            $receipt = edufy_runtime_preflight($base);
            $assert($receipt['runtime'] === $profile['id'] && $receipt['process'] === $role, 'Selector pair mismatch');
            $assert(! file_exists($base.'/vendor/autoload-ran'), 'Preflight executed Composer');
            $pairs++;
        }
    }
    $assert($pairs === 56, 'Canonical pair count changed');
    $base = $directory.'/school';
    $environment(null, 'http');
    $reject(fn () => edufy_runtime_preflight($base), 'Missing runtime accepted');
    $environment('school', null);
    $reject(fn () => edufy_runtime_preflight($base), 'Missing process accepted');
    $environment('school', 'realtime');
    $reject(fn () => edufy_runtime_preflight($base), 'Undeclared process accepted');
    $environment('unknown', 'http');
    $reject(fn () => edufy_runtime_preflight($base), 'Foreign runtime accepted');
    $environment('school', 'http');
    $_ENV['APP_RUNTIME'] = 'identity';
    $reject(fn () => edufy_runtime_preflight($base), 'Conflicting selector accepted');
    unset($_ENV['APP_RUNTIME']);
    putenv('APP_CONFIG_CACHE=/tmp/foreign.php');
    $reject(fn () => edufy_runtime_preflight($base), 'Foreign config path accepted');
    putenv('APP_CONFIG_CACHE');
    putenv('APP_REVISION='.str_repeat('b', 40));
    $reject(fn () => edufy_runtime_preflight($base), 'Foreign revision accepted');
    putenv('APP_REVISION');
    $selection = edufy_runtime_preflight($base);
    $cache = new CacheIdentity($selection);
    foreach (CacheIdentity::FILES as $kind => $filename) {
        $cache->write($kind, '<?php return '.var_export(['kind' => $kind], true).';');
        $assert((require $cache->path($kind)) === ['kind' => $kind], 'Generated cache roundtrip failed');
    }
    foreach (CacheIdentity::FILES as $kind => $filename) {
        $path = $cache->root().'/'.$filename;
        $old = file_get_contents($path);
        file_put_contents($path, '<?php file_put_contents(__DIR__."/sentinel", "executed"); return [];');
        $reject(fn () => edufy_runtime_preflight($base), 'Unsealed cache payload accepted');
        $assert(! file_exists($cache->root().'/sentinel'), 'Rejected cache PHP executed');
        file_put_contents($path, $old);
    }
    $identityPath = $cache->root().'/identity.json';
    $identityBytes = file_get_contents($identityPath);
    foreach (['runtime', 'process', 'revision', 'composition_sha256', 'artifact_sha256'] as $field) {
        $identity = json_decode($identityBytes, true, flags: JSON_THROW_ON_ERROR);
        $identity[$field] = 'foreign';
        file_put_contents($identityPath, json_encode($identity, JSON_THROW_ON_ERROR));
        $reject(fn () => edufy_runtime_preflight($base), 'Foreign cache identity accepted: '.$field);
    }
    file_put_contents($identityPath, $identityBytes);
    rename($identityPath, $identityPath.'.removed');
    $reject(fn () => edufy_runtime_preflight($base), 'Missing identity accepted');
    rename($identityPath.'.removed', $identityPath);
    file_put_contents($cache->root().'/extra.php', '<?php exit(99);');
    $reject(fn () => edufy_runtime_preflight($base), 'Extra cached PHP accepted');
    unlink($cache->root().'/extra.php');
    $path = $cache->root().'/config.php';
    $old = file_get_contents($path);
    unlink($path);
    symlink($base.'/bootstrap/app.php', $path);
    $reject(fn () => edufy_runtime_preflight($base), 'Foreign cache symlink accepted');
    unlink($path);
    file_put_contents($path, $old);
    $cache->seal(true);
    $reject(fn () => $cache->write('config', '<?php return [];'), 'Sealed cache mutated');
    $assert(! file_exists($base.'/vendor/autoload-ran'), 'Negative preflight executed autoload');
    mkdir($base.'/public', 0700);
    mkdir($base.'/storage/framework', 0700, recursive: true);
    copy($root.'/artisan', $base.'/artisan');
    copy($root.'/public/index.php', $base.'/public/index.php');
    file_put_contents($base.'/storage/framework/maintenance.php', '<?php file_put_contents(__DIR__."/maintenance-ran", "yes");');
    $environment(null, null);
    foreach ([$base.'/artisan', $base.'/public/index.php'] as $entrypoint) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, $entrypoint], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $assert(proc_close($process) !== 0 && str_contains($output, 'APP_RUNTIME is required'), 'Entrypoint did not reject missing selector first');
    }
    $assert(! file_exists($base.'/vendor/autoload-ran'), 'Entrypoint executed Composer before preflight');
    $assert(! file_exists($base.'/storage/framework/maintenance-ran'), 'Entrypoint executed legacy maintenance PHP');
    echo json_encode(['assertions' => $count, 'selector_pairs' => $pairs, 'cache_kinds' => 5, 'database' => 'not_loaded', 'scope' => 'standalone_preflight_not_runtime_matrix'], JSON_THROW_ON_ERROR)."\n";
} finally {
    $environment(null, null);
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        if ($entry->isDir() && ! $entry->isLink()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($directory);
}
