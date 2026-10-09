<?php

declare(strict_types=1);

namespace Platform\Application\Scaffold;

use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;
use RuntimeException;

final readonly class ScaffoldModule
{
    public function __construct(private Filesystem $files) {}

    /**
     * @return list<string>
     */
    public static function remainingBootstrapSteps(string $name): array
    {
        return [
            "Add {$name} to architecture/manifests/modules.json and its owner profile in architecture/manifests/profiles.json",
            'Run python3 scripts/hybrid/catalog.py generate and update the module map human table',
            "Add {$name} and {$name}Contracts layers and rules to deptrac.yaml",
            'Run composer dump-autoload',
            "Register events-registry.json if {$name} emits domain events",
            'Arch tests fail until registry, PSR-4, directories, and Deptrac match',
        ];
    }

    public function handle(string $name, string $projectRoot, bool $registerHostBootstrap = true): ScaffoldModuleResult
    {
        if (preg_match('/^[A-Z][A-Za-z0-9]*$/', $name) !== 1) {
            throw new InvalidArgumentException('Module name must be PascalCase alphanumeric.');
        }

        $modulePath = $projectRoot.'/Modules/'.$name;

        foreach (['Domain', 'Application', 'Infrastructure', 'Presentation', 'Contracts'] as $layer) {
            $layerPath = "{$modulePath}/src/{$layer}";
            $this->files->ensureDirectoryExists(path: $layerPath);
            $this->files->copy(
                path: $this->stubPath(name: 'layer.gitkeep.stub'),
                target: "{$layerPath}/.gitkeep",
            );
        }

        $providerPath = "{$modulePath}/src/{$name}ServiceProvider.php";

        if (! $this->files->exists(path: $providerPath)) {
            $this->files->put(
                path: $providerPath,
                contents: str_replace(
                    search: '{{ module }}',
                    replace: $name,
                    subject: $this->files->get(path: $this->stubPath(name: 'module-provider.stub')),
                ),
            );
        }

        if ($registerHostBootstrap) {
            $this->registerAutoload(name: $name, projectRoot: $projectRoot);
            $this->registerProvider(name: $name, projectRoot: $projectRoot);
        }

        return new ScaffoldModuleResult(
            name: $name,
            modulePath: $modulePath,
            remainingSteps: self::remainingBootstrapSteps(name: $name),
        );
    }

    private function registerAutoload(string $name, string $projectRoot): void
    {
        $composerPath = $projectRoot.'/composer.json';

        $this->mutateLockedFile($composerPath, function (string $contents) use ($name): string {
            /** @var array{autoload?: array{psr-4?: array<string, string>}} $composer */
            $composer = json_decode(json: $contents, associative: true, flags: JSON_THROW_ON_ERROR);
            $composer['autoload']['psr-4']["{$name}\\"] = "Modules/{$name}/src/";

            return json_encode(
                value: $composer,
                flags: JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ).PHP_EOL;
        });
    }

    private function registerProvider(string $name, string $projectRoot): void
    {
        $providersPath = $projectRoot.'/bootstrap/providers.php';
        $provider = "    {$name}\\{$name}ServiceProvider::class,";

        $this->mutateLockedFile($providersPath, function (string $contents) use ($provider): string {
            if (str_contains(haystack: $contents, needle: $provider)) {
                return $contents;
            }

            $updated = preg_replace(
                pattern: '/\n\];\s*$/',
                replacement: "\n{$provider}\n];\n",
                subject: $contents,
            );

            if (! is_string($updated)) {
                throw new InvalidArgumentException('Cannot update bootstrap/providers.php.');
            }

            return $updated;
        });
    }

    /**
     * @param  callable(string): string  $mutator
     */
    private function mutateLockedFile(string $path, callable $mutator): void
    {
        $handle = fopen($path, 'c+');

        if ($handle === false) {
            throw new RuntimeException("Cannot open {$path}.");
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                throw new RuntimeException("Cannot lock {$path}.");
            }

            rewind($handle);
            $contents = stream_get_contents($handle);

            if ($contents === false) {
                throw new RuntimeException("Cannot read {$path}.");
            }

            $updated = $mutator($contents);
            rewind($handle);

            if (! ftruncate($handle, 0)) {
                throw new RuntimeException("Cannot truncate {$path}.");
            }

            if (fwrite($handle, $updated) === false) {
                throw new RuntimeException("Cannot write {$path}.");
            }

            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function stubPath(string $name): string
    {
        return dirname(__DIR__, 3)."/stubs/module/{$name}";
    }
}
