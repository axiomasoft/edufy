<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Platform\Application\Scaffold\ScaffoldModule;
use Platform\Presentation\Console\MakeModuleCommand;

function e14aFixtureRoot(Filesystem $files): string
{
    $root = storage_path('framework/testing/e14a-'.bin2hex(random_bytes(4)));
    $files->ensureDirectoryExists(path: $root.'/bootstrap');
    $files->put(path: $root.'/composer.json', contents: <<<'JSON'
{
    "autoload": {
        "psr-4": {}
    }
}
JSON);
    $files->put(path: $root.'/bootstrap/providers.php', contents: <<<'PHP'
<?php

return [
];

PHP);

    return $root;
}

function e14aScaffolder(): ScaffoldModule
{
    return new ScaffoldModule(new Filesystem);
}

afterEach(function (): void {
    $files = new Filesystem;
    $root = storage_path('framework/testing');

    foreach ($files->directories($root) as $directory) {
        if (str_starts_with(basename($directory), 'e14a-')) {
            $files->deleteDirectory($directory);
        }
    }
});

it('generates a fixture module whose provider matches the canon stub and does not claim ready', function (): void {
    $files = new Filesystem;
    $root = e14aFixtureRoot($files);
    $result = e14aScaffolder()->handle(name: 'FixtureMod', projectRoot: $root, registerHostBootstrap: true);

    expect($result->remainingSteps)->toBe(ScaffoldModule::remainingBootstrapSteps(name: 'FixtureMod'))
        ->and($result->remainingSteps)->toContain('Add FixtureMod to architecture/manifests/modules.json and its owner profile in architecture/manifests/profiles.json')
        ->and($result->remainingSteps)->toContain('Run python3 scripts/hybrid/catalog.py generate and update the module map human table')
        ->and($result->remainingSteps)->toContain('Add FixtureMod and FixtureModContracts layers and rules to deptrac.yaml')
        ->and(is_dir(base_path('Modules/FixtureMod')))->toBeFalse();

    $provider = $files->get(path: $result->modulePath.'/src/FixtureModServiceProvider.php');
    $stub = $files->get(path: base_path('modules/platform/Platform/stubs/module/module-provider.stub'));

    expect($provider)->toContain('namespace FixtureMod;')
        ->and($provider)->toContain('Neighbor modules depend on Contracts')
        ->and($provider)->toContain('without an Action suffix')
        ->and($provider)->not->toContain('Use the Action and Service suffixes')
        ->and($provider)->not->toContain('Actions are external entry points')
        ->and($stub)->toContain('without an Action suffix');

    foreach (['Domain', 'Application', 'Infrastructure', 'Presentation', 'Contracts'] as $layer) {
        expect($files->isDirectory(directory: $result->modulePath.'/src/'.$layer))->toBeTrue();
    }

    $composer = json_decode($files->get(path: $root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($composer['autoload']['psr-4']['FixtureMod\\'])->toBe('Modules/FixtureMod/src/')
        ->and($files->get(path: $root.'/bootstrap/providers.php'))->toContain('FixtureMod\\FixtureModServiceProvider::class');
});

it('rejects a non-PascalCase module name', function (): void {
    $files = new Filesystem;
    $root = e14aFixtureRoot($files);

    expect(fn () => e14aScaffolder()->handle(name: 'not-valid', projectRoot: $root, registerHostBootstrap: false))
        ->toThrow(InvalidArgumentException::class);
});

it('does not overwrite an existing provider in the fixture', function (): void {
    $files = new Filesystem;
    $root = e14aFixtureRoot($files);
    $providerPath = $root.'/Modules/KeptMod/src/KeptModServiceProvider.php';
    $files->ensureDirectoryExists(path: dirname($providerPath));
    $files->put(path: $providerPath, contents: "<?php\nnamespace KeptMod;\nclass KeptModServiceProvider {}\n");

    e14aScaffolder()->handle(name: 'KeptMod', projectRoot: $root, registerHostBootstrap: false);

    expect($files->get(path: $providerPath))->toContain('class KeptModServiceProvider {}')
        ->and($files->get(path: $providerPath))->not->toContain('Contracts is the only public module surface');
});

it('registers two sequential fixture modules without duplicating providers', function (): void {
    $files = new Filesystem;
    $root = e14aFixtureRoot($files);
    $scaffolder = e14aScaffolder();

    $scaffolder->handle(name: 'AlphaMod', projectRoot: $root, registerHostBootstrap: true);
    $scaffolder->handle(name: 'AlphaMod', projectRoot: $root, registerHostBootstrap: true);
    $scaffolder->handle(name: 'BetaMod', projectRoot: $root, registerHostBootstrap: true);

    $providers = $files->get(path: $root.'/bootstrap/providers.php');
    expect(substr_count($providers, 'AlphaMod\\AlphaModServiceProvider::class'))->toBe(1)
        ->and(substr_count($providers, 'BetaMod\\BetaModServiceProvider::class'))->toBe(1);
});

it('serializes concurrent fixture scaffolds with exclusive file locks', function (): void {
    $files = new Filesystem;
    $root = e14aFixtureRoot($files);
    $worker = base_path('tests/Unit/Arch/Fixtures/scaffold-worker.php');
    $autoload = base_path('vendor/autoload.php');

    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $processes = [];
    $pipes = [];

    foreach (['GammaMod', 'DeltaMod'] as $name) {
        $processes[$name] = proc_open(
            [PHP_BINARY, $worker, $root, $name, $autoload],
            $descriptors,
            $pipes[$name],
        );
    }

    foreach ($processes as $name => $process) {
        $stderr = stream_get_contents($pipes[$name][2]);
        $stdout = stream_get_contents($pipes[$name][1]);
        fclose($pipes[$name][1]);
        fclose($pipes[$name][2]);
        $status = proc_close($process);

        expect($status)->toBe(0)
            ->and($stderr.$stdout)->not->toContain('Exception');
    }

    $providers = $files->get(path: $root.'/bootstrap/providers.php');
    $composer = json_decode($files->get(path: $root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($providers)->toContain('GammaMod\\GammaModServiceProvider::class')
        ->and($providers)->toContain('DeltaMod\\DeltaModServiceProvider::class')
        ->and($composer['autoload']['psr-4']['GammaMod\\'])->toBe('Modules/GammaMod/src/')
        ->and($composer['autoload']['psr-4']['DeltaMod\\'])->toBe('Modules/DeltaMod/src/');
});

it('describes make:module as incomplete registry bootstrap, not ready', function (): void {
    $command = app(MakeModuleCommand::class);

    expect($command->getDescription())->toContain('Registry/Deptrac bootstrap remains manual.')
        ->and($command->getDescription())->not->toContain('is ready');
});
