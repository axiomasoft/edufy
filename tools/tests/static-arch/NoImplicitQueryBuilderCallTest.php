<?php

declare(strict_types=1);

it('requires explicit Eloquent query builders in service isolation', function (): void {
    $tools = dirname(__DIR__, 2);
    expect(file_get_contents($tools.'/bin/isolation'))->toContain('noImplicitQueryBuilderCall: true\n');

    $tmp = sys_get_temp_dir().'/edufy-implicit-query-'.bin2hex(random_bytes(8));
    if (! mkdir($tmp, 0700)) {
        throw new RuntimeException("Cannot create {$tmp}");
    }
    try {
        $fixture = $tmp.'/FixtureModel.php';
        $config = $tmp.'/phpstan.neon';
        file_put_contents($config, <<<NEON
includes:
    - {$tools}/vendor/larastan/larastan/extension.neon
parameters:
    level: 0
    tmpDir: {$tmp}/cache
    noImplicitQueryBuilderCall: true
    paths:
        - {$fixture}

NEON);
        $cmd = 'cd '.escapeshellarg($tmp).' && APP_PACKAGES_CACHE='.escapeshellarg($tmp.'/packages.php')
            .' APP_SERVICES_CACHE='.escapeshellarg($tmp.'/services.php').' '.escapeshellarg(PHP_BINARY)
            .' '.escapeshellarg($tools.'/vendor/bin/phpstan').' analyse -c '.escapeshellarg($config)
            .' --no-progress --no-ansi --error-format=json 2>'.escapeshellarg($tmp.'/phpstan.stderr');

        foreach (['where' => 1, 'query()->where' => 0] as $call => $expected) {
            file_put_contents($fixture, <<<PHP_FIXTURE
<?php

final class FixtureModel extends \Illuminate\Database\Eloquent\Model {}

FixtureModel::{$call}('id', 1);
PHP_FIXTURE);
            $lines = [];
            exec($cmd, $lines, $exit);
            $output = implode("\n", $lines);
            $report = json_decode($output, true);
            if (! is_array($report)) {
                throw new RuntimeException('Invalid PHPStan report: '.$output."\n".file_get_contents($tmp.'/phpstan.stderr'));
            }
            $messages = $report['files'][$fixture]['messages'] ?? [];
            expect($report['errors'])->toBeEmpty();
            expect(array_column($messages, 'identifier'))->toBe($expected === 1 ? ['larastan.noImplicitQueryBuilderCall'] : []);
            expect($exit)->toBe($expected);
        }
    } finally {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            if ($file->isDir() && ! $file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($tmp);
    }
});
