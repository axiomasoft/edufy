<?php

declare(strict_types=1);

// Exercise the real generator with controlled metadata only: no Git history or database.
require __DIR__.'/../bin/lib/workspace.php';

use function EdufyTools\encodeJson;
use function EdufyTools\readJson;
use function EdufyTools\root;

$workspace = sys_get_temp_dir().'/edufy-new-service-check-'.bin2hex(random_bytes(8));
$passed = 0;
$commands = 0;
$expect = static function (bool $condition, string $name) use (&$passed): void {
    if (! $condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
};
$put = static function (string $path, string $contents) use ($workspace): void {
    $file = $workspace.'/'.$path;
    if (! is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    if (file_put_contents($file, $contents) !== strlen($contents)) {
        throw new RuntimeException('cannot write '.$file);
    }
};
$cleanup = static function (string $path) use (&$cleanup): void {
    foreach (new FilesystemIterator($path) as $entry) {
        if ($entry->isDir() && ! $entry->isLink()) {
            $cleanup($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($path);
};
$snapshot = static function () use ($workspace): array {
    clearstatcache();
    $paths = ['.' => $workspace];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $entry) {
        $paths[substr($entry->getPathname(), strlen($workspace) + 1)] = $entry->getPathname();
    }
    ksort($paths);
    $result = [];
    foreach ($paths as $relative => $path) {
        $result[$relative] = [
            'type' => is_dir($path) ? 'directory' : 'file',
            'mode' => fileperms($path) & 07777,
            'mtime' => filemtime($path),
        ];
        if (is_file($path)) {
            $result[$relative]['sha256'] = hash_file('sha256', $path);
        }
    }

    return $result;
};
$run = static function (string $name, array $arguments) use ($workspace, $snapshot, &$commands): array {
    // Old mtimes make even a same-byte rewrite visible, including new or removed empty directories.
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        if (! $entry->isLink() && ! touch($entry->getPathname(), 946684800)) {
            throw new RuntimeException('cannot set fixture mtime: '.$entry->getPathname());
        }
    }
    if (! touch($workspace, 946684800)) {
        throw new RuntimeException('cannot set fixture root mtime');
    }
    $before = $snapshot();
    $command = [PHP_BINARY, $workspace.'/tools/bin/new-service', ...$arguments];
    $started = gmdate('Y-m-d\TH:i:s\Z');
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workspace);
    if (! is_resource($process)) {
        throw new RuntimeException('cannot run new-service');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $finished = gmdate('Y-m-d\TH:i:s\Z');
    $after = $snapshot();
    $changed = [];
    foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $path) {
        if (($before[$path] ?? null) !== ($after[$path] ?? null)) {
            $changed[] = $path;
        }
    }
    $commands++;
    echo 'CASE '.json_encode([
        'name' => $name, 'command' => $command, 'cwd' => $workspace,
        'started_at' => $started, 'finished_at' => $finished, 'exit' => $exit,
        'entries_before' => count($before), 'entries_after' => count($after),
        'before_sha256' => hash('sha256', encodeJson($before)),
        'after_sha256' => hash('sha256', encodeJson($after)),
        'changed_paths' => $changed, 'stdout' => $stdout, 'stderr' => $stderr,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;

    return [$exit, $stdout, $stderr, $before, $after];
};
$check = static function (string $name, int $expectedExit, string $diagnostic, array $arguments = ['--check']) use ($run, $expect): void {
    [$exit, $stdout, $stderr, $before, $after] = $run($name, $arguments);
    $expect($exit === $expectedExit && str_contains($stdout.$stderr, $diagnostic), $name.' verdict and diagnostic');
    $expect($before !== [] && $before === $after, $name.' preserves the full content/mode/mtime tree snapshot');
};

try {
    foreach (['tools/bin/new-service', 'tools/bin/lib/workspace.php'] as $file) {
        $put($file, file_get_contents(root().'/'.$file));
    }
    if (is_file(root().'/tools/vendor/autoload.php')) {
        symlink(root().'/tools/vendor', $workspace.'/tools/vendor');
    }
    $profiles = ['profiles' => [
        ['id' => 'catalog', 'kind' => 'owner', 'modules' => ['Catalog', 'Search'], 'schema' => 'catalog', 'process_roles' => ['http', 'console', 'worker']],
        ['id' => 'portal', 'kind' => 'bff', 'modules' => [], 'process_roles' => ['http', 'console']],
    ]];
    $put('architecture/manifests/profiles.json', encodeJson($profiles));
    $put('architecture/manifests/private-packages.json', encodeJson(['checkout_root' => 'private', 'repositories' => []]));
    foreach (['kernel', 'runtime', 'outbox', 'testing', 'wire'] as $package) {
        $put('packages/'.$package.'/composer.json', encodeJson(['name' => 'edufy/'.$package, 'type' => 'library']));
    }
    foreach (['Catalog' => [], 'Search' => ['Catalog']] as $module => $dependencies) {
        $put('modules/catalog/'.$module.'/composer.json', encodeJson([
            'name' => 'edufy/'.strtolower($module),
            'require' => ['php' => '~8.6.0', 'edufy/wire' => 'dev-main', 'vendor/search' => '^1.0'],
            'extra' => ['laravel' => ['providers' => ['Fixture\\'.$module.'ServiceProvider']], 'edufy' => ['depends_on' => $dependencies]],
        ]));
    }
    $compose = "services:\n  pgsql:\n    image: postgres:18\n";
    $put('compose.yaml', $compose);
    $generated = [
        'composer.json', 'artisan', 'bootstrap/app.php', 'bootstrap/providers.php', 'bootstrap/cache/.gitignore',
        'storage/app/.gitignore', 'storage/framework/cache/.gitignore', 'storage/framework/sessions/.gitignore',
        'storage/framework/views/.gitignore', 'storage/logs/.gitignore', 'phpunit.xml',
        'tests/Boot/BootTest.php', 'tests/Component/ComponentTest.php', 'public/index.php',
    ];

    [$exit, $stdout, , $before, $after] = $run('normal initial generation', ['--all']);
    $expect($exit === 0 && str_contains($stdout, 'created apps/catalog/service.json')
        && str_contains($stdout, 'created apps/portal/service.json') && $before !== $after, 'normal generation creates both missing apps and manifests');
    $baseline = ['compose.yaml' => file_get_contents($workspace.'/compose.yaml')];
    foreach (['catalog', 'portal'] as $id) {
        foreach (['service.json', ...$generated] as $file) {
            $path = 'apps/'.$id.'/'.$file;
            $expect(is_file($workspace.'/'.$path) && filesize($workspace.'/'.$path) > 0, 'nonempty generated '.$path);
            $baseline[$path] = file_get_contents($workspace.'/'.$path);
        }
    }
    $catalog = readJson($workspace.'/apps/catalog/service.json');
    $portal = readJson($workspace.'/apps/portal/service.json');
    $composer = readJson($workspace.'/apps/catalog/composer.json');
    $expect($catalog['kind'] === 'owner' && $catalog['modules'] === ['Catalog', 'Search'] && $catalog['db']['schema'] === 'catalog'
        && $portal['kind'] === 'bff' && $portal['modules'] === [] && $portal['db']['schema'] === null, 'nonempty owner modules and module-free BFF are generated from profiles');
    $expect(isset($composer['require']['edufy/catalog'], $composer['require']['edufy/search'], $composer['require']['edufy/wire'])
        && str_contains($baseline['apps/catalog/bootstrap/providers.php'], 'CatalogServiceProvider::class')
        && str_contains($baseline['apps/catalog/bootstrap/providers.php'], 'SearchServiceProvider::class')
        && $baseline['compose.yaml'] === $compose, 'normal generation includes module dependencies and providers and preserves Compose');
    $check('healthy baseline', 0, 'new-service check: OK');

    // Keep every generated-file comparison and the Compose guard observable, across owner and BFF apps.
    foreach (['catalog', 'portal'] as $id) {
        foreach ($generated as $file) {
            $path = 'apps/'.$id.'/'.$file;
            $put($path, $baseline[$path]."\n# deliberate drift\n");
            $check('drift '.$path, 1, $path.' differs from the generator');
            $put($path, $baseline[$path]);
        }
    }
    foreach (["  svc-school:\n    image: postgres:18\n", "    volumes: [/home/user/packages:/repo]\n"] as $legacy) {
        $put('compose.yaml', $compose.$legacy);
        $check('forbidden Compose entry', 1, 'compose.yaml (forbidden legacy app/svc-* or host path)');
        [$exit, , $stderr, $before, $after] = $run('normal generation refuses legacy Compose', ['--all', '--force']);
        $expect($exit === 1 && str_contains($stderr, 'compose.yaml') && $before === $after, 'normal generation fails before writing any files');
    }
    $put('compose.yaml', $compose);
    $put('apps/catalog/composer.json', $baseline['apps/catalog/composer.json']."\n");
    $check('force cannot write during check', 1, 'apps/catalog/composer.json differs from the generator', ['--check', '--force']);
    $put('apps/catalog/composer.json', $baseline['apps/catalog/composer.json']);
    unlink($workspace.'/apps/catalog/public/index.php');
    $check('missing generated file', 1, 'apps/catalog/public/index.php differs from the generator');
    $put('apps/catalog/public/index.php', $baseline['apps/catalog/public/index.php']);

    unlink($workspace.'/apps/catalog/service.json');
    $check('missing manifest in existing profile-selected app', 1, 'apps/catalog/service.json is missing');
    $check('force cannot create a missing manifest during check', 1, 'apps/catalog/service.json is missing', ['--check', '--force']);
    $put('apps/catalog/service.json', $baseline['apps/catalog/service.json']);
    $cleanup($workspace.'/apps/portal');
    $check('missing profile-selected app', 1, 'apps/portal/service.json is missing');
    foreach (['service.json', ...$generated] as $file) {
        $put('apps/portal/'.$file, $baseline['apps/portal/'.$file]);
    }
    chmod($workspace.'/apps/portal/artisan', 0755);

    $staleProfiles = $profiles;
    $staleProfiles['profiles'][] = ['id' => 'retired', 'kind' => 'owner', 'modules' => ['Retired'], 'process_roles' => ['http', 'console']];
    $put('architecture/manifests/profiles.json', encodeJson($staleProfiles));
    $check('stale profile with missing app and module', 1, 'apps/retired/service.json is missing');
    $put('architecture/manifests/profiles.json', encodeJson($profiles));
    $invalid = $catalog;
    $invalid['modules'] = ['Retired'];
    $put('apps/catalog/service.json', encodeJson($invalid));
    $check('existing manifest module mismatch', 1, 'modules [Retired] != modules/catalog/* [Catalog, Search]');
    $put('apps/catalog/service.json', $baseline['apps/catalog/service.json']);

    // Normal --all --force still bootstraps missing metadata and repairs generated drift.
    unlink($workspace.'/apps/catalog/service.json');
    $put('apps/catalog/composer.json', "deliberate drift\n");
    $cleanup($workspace.'/apps/portal');
    [$exit, $stdout, , $before, $after] = $run('normal authorized regeneration', ['--all', '--force']);
    $expect($exit === 0 && str_contains($stdout, 'created apps/catalog/service.json')
        && str_contains($stdout, 'created apps/portal/service.json') && $before !== $after, 'normal force generation restores missing apps, manifests and drift');
    foreach ($baseline as $path => $contents) {
        $expect(file_get_contents($workspace.'/'.$path) === $contents, 'normal regeneration matches baseline '.$path);
    }
    $expect((fileperms($workspace.'/apps/portal/artisan') & 0777) === 0755, 'normal generation makes artisan executable');
    $check('healthy regenerated baseline', 0, 'new-service check: OK');
    echo "new-service-check-readonly: {$passed} assertions passed; {$commands} real generator invocations\n";
} finally {
    if (is_dir($workspace)) {
        $cleanup($workspace);
    }
}
