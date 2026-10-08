#!/usr/bin/env php
<?php

declare(strict_types=1);

// Build tooling only. Never requires application/vendor/autoload.php or boots Laravel.
function fail(string $message): never
{
    throw new RuntimeException($message);
}

function readJson(string $path): array
{
    $value = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    return is_array($value) ? $value : fail("JSON object required: {$path}");
}

function writeJson(string $path, array $value): void
{
    file_put_contents($path, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
}

function inside(string $root, string $path): string
{
    $path = str_starts_with($path, '/') ? $path : $root.'/'.$path;
    if (str_contains($path, '\\') || in_array('..', explode('/', $path), true) || in_array('.', explode('/', $path), true)) {
        fail('Traversal or noncanonical input path');
    }
    $resolved = realpath($path);
    if ($resolved === false || $resolved !== $path || ! str_starts_with($resolved.'/', $root.'/')) {
        fail("Input/output must exist inside project: {$path}");
    }
    $relative = substr($resolved, strlen($root) + 1);
    $walk = $root;
    foreach (explode('/', $relative) as $part) {
        $walk .= '/'.$part;
        if (is_link($walk)) {
            fail("Symlink input forbidden: {$walk}");
        }
    }
    return $resolved;
}

try {
    $options = getopt('', ['mode:', 'project:', 'input:', 'output:', 'composer:']);
    foreach (['mode', 'project', 'input', 'output', 'composer'] as $required) {
        if (! isset($options[$required]) || ! is_string($options[$required])) {
            fail("Required --{$required}; modes: plan, finalize");
        }
    }
    $project = realpath($options['project']) ?: fail('Missing project');
    $inputPath = inside($project, $options['input']);
    $output = inside($project, $options['output']);
    $phar = realpath($options['composer']) ?: fail('Composer executable missing');
    // Composer itself is a pinned build tool; package paths never come from this path.
    Phar::loadPhar($phar);
    require 'phar://composer.phar/vendor/autoload.php';
    $input = readJson($inputPath);
    $loader = new Composer\Package\Loader\ArrayLoader();

    if ($options['mode'] === 'plan') {
        $lock = readJson(inside($project, $input['lock']));
        $originalRoot = readJson(inside($project, $input['composer_json']));
        $records = [];
        $repository = new Composer\Repository\InstalledArrayRepository();
        foreach ($lock['packages'] as $record) {
            $records[$record['name']] = $record;
            $repository->addPackage($loader->load($record));
        }
        $installed = new Composer\Repository\InstalledRepository([$repository]);
        $selected = [];
        $edges = [];
        $pending = [];
        foreach ($input['roots'] as $name) {
            if (! isset($records[$name]) || $name === 'laravel/tinker') {
                fail("Unknown or development root: {$name}");
            }
            $pending[] = $name;
        }
        while ($pending !== []) {
            $name = array_shift($pending);
            if (isset($selected[$name])) {
                continue;
            }
            $selected[$name] = $records[$name];
            foreach ($records[$name]['require'] ?? [] as $dependency => $constraint) {
                if (Composer\Repository\PlatformRepository::isPlatformPackage($dependency)) {
                    $edges[] = ['from' => $name, 'require' => $dependency, 'constraint' => $constraint, 'satisfied_by' => '@platform'];
                    continue;
                }
                $matches = [];
                foreach ($installed->findPackagesWithReplacersAndProviders($dependency, $constraint) as $package) {
                    $matches[$package->getName()] = $package->getName();
                }
                $preferred = $input['satisfiers'][$name.':'.$dependency] ?? null;
                if ($preferred !== null) {
                    if (! isset($matches[$preferred])) {
                        fail("Invalid explicit satisfier: {$name}:{$dependency}");
                    }
                    $matches = [$preferred => $preferred];
                }
                if (count($matches) !== 1) {
                    fail("Expected one locked satisfier for {$name}:{$dependency} {$constraint}; found ".implode(',', $matches));
                }
                $satisfier = array_values($matches)[0];
                if ($satisfier === 'laravel/tinker') {
                    fail('Tooling dependency entered runtime closure');
                }
                $edges[] = ['from' => $name, 'require' => $dependency, 'constraint' => $constraint, 'satisfied_by' => $satisfier];
                $pending[] = $satisfier;
            }
        }
        ksort($selected);
        $require = $originalRoot['require'] ?? [];
        $require = array_filter($require, fn (string $name): bool => Composer\Repository\PlatformRepository::isPlatformPackage($name), ARRAY_FILTER_USE_KEY);
        foreach ($input['roots'] as $name) {
            $require[$name] = $originalRoot['require'][$name] ?? $selected[$name]['version'];
            if (str_starts_with($selected[$name]['version'], 'dev-')) {
                $require[$name] = $selected[$name]['version'];
            }
        }
        ksort($require);
        $root = [
            'name' => 'edufy/runtime-'.$input['runtime'], 'type' => 'project',
            'description' => 'Immutable projected Edufy owner artifact.', 'license' => 'MIT',
            'require' => $require, 'autoload' => $input['autoload'],
            'repositories' => ['packagist.org' => false],
            'extra' => ['laravel' => ['dont-discover' => ['*']]],
            'config' => ['allow-plugins' => false, 'optimize-autoloader' => true, 'classmap-authoritative' => true,
                'platform-check' => true, 'autoloader-suffix' => $input['suffix']],
            'minimum-stability' => $lock['minimum-stability'], 'prefer-stable' => $lock['prefer-stable'],
        ];
        $derived = $lock;
        $derived['packages'] = array_values($selected);
        $derived['packages-dev'] = [];
        $derived['aliases'] = array_values(array_filter($lock['aliases'], fn (array $alias): bool => isset($selected[$alias['package']])));
        $derived['stability-flags'] = array_intersect_key($lock['stability-flags'], $selected);
        $derived['platform-dev'] = [];
        $rootJson = json_encode($root, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $derived['content-hash'] = Composer\Package\Locker::getContentHash($rootJson);
        file_put_contents($output.'/composer.json', $rootJson);
        writeJson($output.'/composer.lock', $derived);
        $result = ['schema_version' => 1, 'packages' => array_values($selected), 'edges' => $edges,
            'root_lock_sha256' => hash_file('sha256', $input['lock']),
            'composer_version' => Composer\Composer::VERSION, 'composer_sha256' => hash_file('sha256', $phar),
            'php_version' => PHP_VERSION, 'revision' => $input['revision'] ?? null];
        writeJson($output.'/projection.json', $result);
    } elseif ($options['mode'] === 'inspect') {
        $relative = static function (string $path) use ($output): string {
            $real = realpath($path);
            if ($real === false || ! str_starts_with($real, $output.'/')) {
                fail('Generated metadata path escapes artifact: '.$path);
            }
            return substr($real, strlen($output) + 1);
        };
        $classmap = require $output.'/vendor/composer/autoload_classmap.php';
        $files = is_file($output.'/vendor/composer/autoload_files.php')
            ? require $output.'/vendor/composer/autoload_files.php' : [];
        $versions = require $output.'/vendor/composer/installed.php';
        $psr = require $output.'/vendor/composer/autoload_psr4.php';
        $namespaces = require $output.'/vendor/composer/autoload_namespaces.php';
        foreach (array_merge($psr, $namespaces) as $paths) {
            foreach ((array) $paths as $path) {
                $relative($path);
            }
        }
        $platformVirtuals = [];
        foreach (readJson($output.'/composer.lock')['packages'] as $record) {
            foreach (array_keys(array_merge($record['provide'] ?? [], $record['replace'] ?? [])) as $name) {
                if (Composer\Repository\PlatformRepository::isPlatformPackage($name)) {
                    $platformVirtuals[] = $name;
                }
            }
        }
        $result = ['classmap' => array_map($relative, $classmap), 'autoload_files' => array_values(array_map($relative, $files)),
            'installed_versions' => array_keys($versions['versions']),
            'platform_virtuals' => array_values(array_unique($platformVirtuals)),
            'builtin_classes' => array_values(array_filter(array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()),
                static fn (string $name): bool => (new ReflectionClass($name))->isInternal()))];
    } elseif ($options['mode'] === 'finalize') {
        $projection = readJson($inputPath);
        chdir($output);
        // Force isolated config; no user's home, global plugin, scripts or repositories.
        putenv('COMPOSER_DISABLE_NETWORK=1');
        putenv('COMPOSER_ROOT_VERSION=1.0.0');
        putenv('COMPOSER_HOME='.$output.'/.composer-tooling');
        putenv('COMPOSER_CACHE_DIR='.$output.'/.composer-tooling/cache');
        if (! is_dir($output.'/.composer-tooling')) {
            mkdir($output.'/.composer-tooling', 0700, true);
        }
        $composer = (new Composer\Factory())->createComposer(new Composer\IO\NullIO(), $output.'/composer.json', true, $output, true, true);
        $composer->getPackage()->setSourceReference($projection['revision']);
        $composer->getPackage()->setDistReference(null);
        $repository = $composer->getRepositoryManager()->getLocalRepository();
        if ($repository->getPackages() !== []) {
            fail('Finalize requires a fresh vendor/composer repository');
        }
        foreach ($projection['packages'] as $record) {
            if (! is_dir($output.'/vendor/'.$record['name'])) {
                fail('Missing materialized package '.$record['name']);
            }
            $package = $loader->load($record);
            $package->setInstallationSource('dist');
            $repository->addPackage($package);
        }
        $repository->setDevPackageNames([]);
        $repository->write(false, $composer->getInstallationManager());
        $generator = $composer->getAutoloadGenerator();
        $generator->setDevMode(false);
        $generator->setRunScripts(false);
        $generator->setClassMapAuthoritative(true);
        $map = $generator->dump($composer->getConfig(), $repository, $composer->getPackage(),
            $composer->getInstallationManager(), 'composer', true, null, $composer->getLocker(), true);
        if ($map->getPsrViolations() !== [] || $map->getAmbiguousClasses(false) !== []) {
            fail('Autoload PSR violation or ambiguous class');
        }
        $checks = [
            ['validate', '--strict', '--no-check-publish'],
            ['install', '--dry-run', '--no-dev', '--no-interaction', '--no-progress'],
            ['check-platform-reqs', '--no-dev'],
        ];
        $validation = [];
        foreach ($checks as $arguments) {
            $process = new Symfony\Component\Process\Process([PHP_BINARY, $phar, '--no-plugins', '--no-scripts', ...$arguments], $output);
            $process->run();
            $validation[$arguments[0]] = ['exit_code' => $process->getExitCode(), 'output' => $process->getOutput().$process->getErrorOutput()];
            if (! $process->isSuccessful()) {
                fail('Projected Composer '.$arguments[0].' failed: '.$validation[$arguments[0]]['output']);
            }
            if ($arguments[0] === 'install' && ! str_contains($validation['install']['output'], 'Nothing to install, update or remove')) {
                fail('Projected install is not a zero-operation roundtrip');
            }
        }
        $result = ['schema_version' => 1, 'packages' => count($projection['packages']), 'classes' => count($map),
            'composer_version' => Composer\Composer::VERSION, 'composer_sha256' => hash_file('sha256', $phar), 'php_version' => PHP_VERSION,
            'validation' => $validation];
    } else {
        fail('Unknown mode');
    }
    echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error::class.': '.$error->getMessage()."\n");
    exit(1);
}
