<?php

namespace Platform\Presentation\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;

final class MakeModuleCommand extends Command
{
    /** @var string */
    protected $signature = 'make:module {name : PascalCase module name}';

    /** @var string */
    protected $description = 'Create an Edufy module skeleton and register its PSR-4 namespace.';

    public function __construct(private readonly Filesystem $files)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $name = (string) $this->argument(key: 'name');

        if (preg_match('/^[A-Z][A-Za-z0-9]*$/', $name) !== 1) {
            throw new InvalidArgumentException('Module name must be PascalCase alphanumeric.');
        }

        $modulePath = base_path(path: "Modules/{$name}");

        foreach (['Domain', 'Application', 'Infrastructure', 'Presentation', 'Contracts'] as $layer) {
            $this->files->ensureDirectoryExists(path: "{$modulePath}/src/{$layer}");
            $this->files->copy(
                path: $this->stubPath(name: 'layer.gitkeep.stub'),
                target: "{$modulePath}/src/{$layer}/.gitkeep",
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

        $this->registerAutoload(name: $name);
        $this->registerProvider(name: $name);

        $this->components->info("Module {$name} is ready.");

        return self::SUCCESS;
    }

    private function registerAutoload(string $name): void
    {
        $composerPath = base_path(path: 'composer.json');
        /** @var array{autoload: array{psr-4: array<string, string>}} $composer */
        $composer = json_decode(
            json: $this->files->get(path: $composerPath),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
        $composer['autoload']['psr-4']["{$name}\\"] = "Modules/{$name}/src/";

        $this->files->put(
            path: $composerPath,
            contents: json_encode(
                value: $composer,
                flags: JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ).PHP_EOL,
        );
    }

    private function registerProvider(string $name): void
    {
        $providersPath = base_path(path: 'bootstrap/providers.php');
        $providers = $this->files->get(path: $providersPath);
        $provider = "    {$name}\\{$name}ServiceProvider::class,";

        if (str_contains(haystack: $providers, needle: $provider)) {
            return;
        }

        $updated = preg_replace(
            pattern: '/\n\];\s*$/',
            replacement: "\n{$provider}\n];\n",
            subject: $providers,
        );

        if ($updated === null) {
            throw new InvalidArgumentException('Cannot update bootstrap/providers.php.');
        }

        $this->files->put(path: $providersPath, contents: $updated);
    }

    private function stubPath(string $name): string
    {
        return dirname(__DIR__, levels: 3)."/stubs/module/{$name}";
    }
}
