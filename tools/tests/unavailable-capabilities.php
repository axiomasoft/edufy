<?php

declare(strict_types=1);

// Focused D20 regressions, no database or network. Full run is wired into gate and CI.
require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/../bin/lib/workspace.php';
require __DIR__.'/../bin/lib/unavailable-capabilities.php';

use Carbon\CarbonImmutable;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;

use function EdufyTools\moduleClassFile;
use function EdufyTools\readJson;
use function EdufyTools\root;
use function EdufyTools\services;
use function EdufyTools\unavailableCapabilities;

$only = $argv[1] ?? '';
if (! in_array($only, ['', '--only=registry', '--only=refusals'], true)) {
    fwrite(STDERR, "Usage: php tools/tests/unavailable-capabilities.php [--only=registry|--only=refusals]\n");
    exit(64);
}
$passed = 0;
$expect = static function (bool $ok, string $name) use (&$passed): void {
    if (! $ok) {
        throw new RuntimeException('FAIL '.$name);
    }
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
};
$registryPath = 'architecture/manifests/unavailable-capabilities.json';
$registry = readJson(root().'/'.$registryPath);
$entries = $registry['entries'];
$expect(count($entries) === 8, 'nonempty exactly eight D20 identities');

if ($only !== '--only=refusals') {
    $workspace = root().'/storage/hybrid/unavailable-capabilities-'.bin2hex(random_bytes(8));
    $original = [];
    $put = static function (string $path, string $content) use ($workspace): void {
        if (! is_dir(dirname($workspace.'/'.$path))) {
            mkdir(dirname($workspace.'/'.$path), 0777, true);
        }
        file_put_contents($workspace.'/'.$path, $content);
    };
    $copy = static function (string $path) use (&$original, $put): void {
        $original[$path] = (string) file_get_contents(root().'/'.$path);
        $put($path, $original[$path]);
    };
    $run = static function (array $ports = [], array $adapters = []) use ($workspace): array {
        $errors = [];
        $files = unavailableCapabilities($workspace, services(), $ports, $adapters, static function (string $error) use (&$errors): void {
            $errors[] = $error;
        });

        return [$files, implode("\n", $errors)];
    };
    $remove = static function (string $dir) use (&$remove): void {
        foreach (new FilesystemIterator($dir) as $file) {
            $file->isDir() ? $remove($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    };
    try {
        $copy($registryPath);
        $copy('architecture/schemas/unavailable-capabilities.schema.json');
        // Copy real sources, not an alternate test implementation or hardlinked mutable files.
        foreach ($entries as $entry) {
            $dir = 'modules/'.$entry['consumer_service'].'/'.$entry['consumer_module'];
            $copy($dir.'/composer.json');
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(root().'/'.$dir.'/src', FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile()) {
                    $copy(substr($file->getPathname(), strlen(root()) + 1));
                }
            }
        }
        [$files, $errors] = $run();
        $expect(count($files) === 8 && $errors === '', 'all approved identities, inherited methods and live bindings validate: '.$errors);
        $mutations = [
            'missing entry' => static function (&$j): void {
                array_pop($j['entries']);
            },
            'duplicate entry' => static function (&$j): void {
                $j['entries'][1] = $j['entries'][0];
            },
            'ninth entry' => static function (&$j): void {
                $j['entries'][] = $j['entries'][0];
            },
            'unknown adapter' => static function (&$j): void {
                $j['entries'][0]['adapter'] .= 'Unknown';
            },
            'wrong consumer' => static function (&$j): void {
                $j['entries'][0]['consumer_service'] = 'school';
            },
            'wrong module' => static function (&$j): void {
                $j['entries'][0]['consumer_module'] = 'Journal';
            },
            'wrong owner' => static function (&$j): void {
                $j['entries'][0]['owner'] = 'platform';
            },
            'wrong port' => static function (&$j): void {
                $j['entries'][0]['port'] .= 'Unknown';
            },
            'wrong method' => static function (&$j): void {
                $j['entries'][0]['methods'] = ['purge'];
            },
            'wrong binding' => static function (&$j): void {
                $j['entries'][0]['binding']['method'] = 'singleton';
            },
            'unknown property' => static function (&$j): void {
                $j['entries'][0]['exemption'] = true;
            },
            'implemented claim' => static function (&$j): void {
                $j['entries'][0]['status'] = 'implemented';
            },
        ];
        foreach ($mutations as $name => $mutate) {
            $changed = $registry;
            $mutate($changed);
            $put($registryPath, json_encode($changed, JSON_THROW_ON_ERROR));
            [$files, $errors] = $run();
            $expect($files === [] && str_contains($errors, 'exactly the eight approved D20 records'), $name.' fails closed');
        }
        $put($registryPath, $original[$registryPath]);
        foreach ($entries as $entry) {
            $dir = 'modules/'.$entry['consumer_service'].'/'.$entry['consumer_module'];
            $psr4 = readJson(root().'/'.$dir.'/composer.json')['autoload']['psr-4'];
            $adapter = substr(moduleClassFile(root().'/'.$dir, $psr4, $entry['adapter']), strlen(root()) + 1);
            $port = substr(moduleClassFile(root().'/'.$dir, $psr4, $entry['port']), strlen(root()) + 1);
            $provider = substr(moduleClassFile(root().'/'.$dir, $psr4, $entry['binding']['provider']), strlen(root()) + 1);
            unlink($workspace.'/'.$adapter);
            [, $errors] = $run();
            $expect(str_contains($errors, 'adapter must resolve'), $entry['adapter'].' stale file rejected');
            $put($adapter, $original[$adapter]);
            $put($port, str_replace('interface ', 'class ', $original[$port]));
            [, $errors] = $run();
            $expect($errors !== '', $entry['port'].' wrong interface rejected');
            $put($port, $original[$port]);
            $short = substr($entry['adapter'], strrpos($entry['adapter'], '\\') + 1);
            $providerTarget = $provider;
            if (! str_contains($original[$providerTarget], $short.'::class')
                && preg_match('/^use\s+([A-Za-z0-9_\\\\]+ServiceProviderRegistration);/m', $original[$providerTarget], $regMatch) === 1) {
                $providerTarget = substr(moduleClassFile(root().'/'.$dir, $psr4, $regMatch[1]), strlen(root()) + 1);
            }
            $put($providerTarget, str_replace($short.'::class', 'null', $original[$providerTarget]));
            [, $errors] = $run();
            $expect(str_contains($errors, 'active provider binding'), $entry['adapter'].' wrong runtime binding rejected');
            $put($providerTarget, str_replace('$this->registerUnavailableAdapters();', '', $original[$providerTarget]));
            [, $errors] = $run();
            $expect(str_contains($errors, 'active provider binding'), $entry['adapter'].' unreachable binding rejected');
            $put($providerTarget, $original[$providerTarget]);
            $put($adapter, $original[$adapter]."\n\\Illuminate\\Support\\Facades\\DB::select('select 1');\n");
            [, $errors] = $run();
            $expect(str_contains($errors, 'refusal before IO at file scope'), $entry['adapter'].' file-scope IO rejected');
            $put($adapter, $original[$adapter]);
            [, $errors] = $run(['content.material_qa_basis.read' => [['port' => $entry['port']]]]);
            $expect(str_contains($errors, 'overlaps an existing operation port'), $entry['adapter'].' operation overlap rejected');
            [, $errors] = $run([], [realpath($workspace.'/'.$adapter) => true]);
            $expect(str_contains($errors, 'overlaps an existing operation adapter'), $entry['adapter'].' adapter overlap rejected');
            foreach ($entry['methods'] as $method) {
                // Mutate each method, not just the first throw in a multi-method adapter.
                $source = $original[$adapter];
                $start = strpos($source, 'function '.$method.'(');
                $throw = strpos($source, 'throw new CapabilityUnavailable(', $start);
                $end = strpos($source, ';', $throw) + 1;
                foreach (['successful availability' => 'return null;', 'foreign SQL' => '\\Illuminate\\Support\\Facades\\DB::select("select 1");',
                    'foreign HTTP' => '\\Illuminate\\Support\\Facades\\Http::get("http://foreign.invalid");'] as $name => $replacement) {
                    $put($adapter, substr($source, 0, $throw).$replacement.substr($source, $end));
                    [, $errors] = $run();
                    $expect(str_contains($errors, 'refusal before IO'), $entry['adapter'].'::'.$method.' rejects '.$name);
                }
                $put($adapter, $source);
            }
        }
        [$files, $errors] = $run();
        $expect(count($files) === 8 && $errors === '', 'all mutation cases restore an independent valid source snapshot');
    } finally {
        if (is_dir($workspace)) {
            $remove($workspace);
        }
    }
}

if ($only !== '--only=registry') {
    // Autoload production module code with tools' framework. No app bootstrap, migrations or database connection.
    $maps = ['Edufy\\Runtime\\' => root().'/packages/runtime/src/', 'Edufy\\Kernel\\' => root().'/packages/kernel/src/'];
    foreach (glob(root().'/modules/*/*/composer.json') as $composer) {
        foreach (readJson($composer)['autoload']['psr-4'] ?? [] as $prefix => $directories) {
            foreach ((array) $directories as $directory) {
                $maps[$prefix] = dirname($composer).'/'.$directory;
            }
        }
    }
    uksort($maps, static fn ($a, $b): int => strlen($b) <=> strlen($a));
    spl_autoload_register(static function (string $class) use ($maps): void {
        foreach ($maps as $prefix => $dir) {
            if (str_starts_with($class, $prefix)) {
                $file = rtrim($dir, '/').'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($file)) {
                    require $file;

                    return;
                }
            }
        }
    });
    foreach ($entries as $entry) {
        $app = new Application(root().'/apps/'.$entry['consumer_service']);
        $app->instance('config', new Repository);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $sql = new class
        {
            public array $attempts = [];

            public function connection(...$args): self
            {
                return $this;
            }

            public function __call(string $method, array $arguments): never
            {
                $this->attempts[] = $method;
                throw new LogicException('D20 adapter attempted SQL before refusing');
            }
        };
        DB::swap($sql);
        $httpAttempts = 0;
        Http::swap(new Factory);
        Http::fake(static function () use (&$httpAttempts): never {
            $httpAttempts++;
            throw new LogicException('D20 adapter attempted HTTP before refusing');
        });
        Http::preventStrayRequests();
        $provider = $entry['binding']['provider'];
        (new $provider($app))->register();
        $bound = $app->make($entry['port']);
        $expect($bound::class === $entry['adapter'], $entry['port'].' resolves through its real provider');
        foreach ($entry['refusals'] as $method => $refusal) {
            $arguments = match ($method) {
                'forTopic' => ['topic', null, null],
                'purge' => ['foreign-model', 'retention.setting', [], CarbonImmutable::parse('2026-10-21T00:00:00Z')],
                default => ['id'],
            };
            $error = null;
            try {
                $bound->{$method}(...$arguments);
            } catch (CapabilityUnavailable $caught) {
                $error = $caught;
            }
            $expect($error instanceof CapabilityUnavailable && $error->operation === $refusal['operation']
                && $error->owner === $entry['owner'] && $error->reason === $refusal['reason']
                && $sql->attempts === [] && $httpAttempts === 0, $entry['adapter'].'::'.$method.' refuses before SQL/HTTP');
            Http::assertNothingSent();
        }
    }
}
echo 'unavailable-capabilities: '.$passed." passed\n";
